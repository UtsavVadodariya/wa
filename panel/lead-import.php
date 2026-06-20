<?php
/**
 * Lead Import — bulk-import leads from a Facebook/Meta Lead Ads export
 * (or any CSV / XLSX file). Two steps:
 *   1) Upload file  → parsed headers + rows are staged in the session.
 *   2) Map columns  → preview, then import.
 *
 * De-duplication is by the file's `id` column (Meta's unique lead id),
 * stored in leads.external_id. Re-importing the same export skips rows
 * whose id already exists.
 */

require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();

// ==========================================================
//  Parsing + mapping helpers
// ==========================================================

/** Normalize a header for matching: lowercase, non-alphanumerics → underscore. */
function imp_norm(string $h): string {
    $n = strtolower(trim($h));
    $n = preg_replace('/[^a-z0-9]+/', '_', $n);
    return trim($n, '_');
}

/** Make sure a string is valid UTF-8 (Meta exports are UTF-8; guard mislabeled files). */
function imp_utf8($v): string {
    $v = (string) $v;
    if ($v === '' || mb_check_encoding($v, 'UTF-8')) return $v;
    return mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
}

/** Meta/Facebook metadata columns we never push into the requirement text. */
function imp_meta_cols(): array {
    return [
        'id', 'created_time', 'ad_id', 'ad_name', 'adset_id', 'adset_name',
        'campaign_id', 'campaign_name', 'form_id', 'form_name', 'is_organic',
        'platform', 'lead_status', 'partner_name', 'conversion_value',
    ];
}

/** Parse a CSV (auto-detects , ; or tab). Returns [headers[], rows[]]. */
function imp_parse_csv(string $path): array {
    $fh = fopen($path, 'r');
    if ($fh === false) throw new Exception('Could not open the uploaded file.');

    $first = fgets($fh);
    if ($first === false) { fclose($fh); throw new Exception('The file is empty.'); }
    $first = preg_replace('/^\xEF\xBB\xBF/', '', $first); // strip UTF-8 BOM

    $counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
    arsort($counts);
    $delim = array_key_first($counts);
    if ($counts[$delim] === 0) $delim = ',';

    rewind($fh);
    $headers = null;
    $rows = [];
    $cap = 5000;

    while (($data = fgetcsv($fh, 0, $delim)) !== false) {
        if ($headers === null) {
            $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($data[0] ?? ''));
            $headers = array_map(fn($c) => imp_utf8(trim((string) $c)), $data);
            continue;
        }
        // skip blank rows
        if (count(array_filter($data, fn($c) => trim((string) $c) !== '')) === 0) continue;
        $rows[] = array_map(fn($c) => imp_utf8((string) $c), $data);
        if (count($rows) >= $cap) break;
    }
    fclose($fh);

    if ($headers === null) throw new Exception('No header row was found in the file.');
    return [$headers, $rows];
}

/**
 * Parse an HTML-table file. Many tools (and "Save As .xls" from some apps)
 * actually produce an HTML <table> with a .xls extension — this reads those.
 */
function imp_parse_html_table(string $path): array {
    $html = file_get_contents($path);
    if ($html === false || trim($html) === '') throw new Exception('The file is empty.');
    $html = imp_utf8($html);

    if (!class_exists('DOMDocument')) {
        throw new Exception('This server cannot read this file type. Please save it as CSV and upload that.');
    }
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();

    $tables = $dom->getElementsByTagName('table');
    if ($tables->length === 0) throw new Exception('No table found in the file.');
    $table = $tables->item(0);

    $headers = null;
    $rows = [];
    foreach ($table->getElementsByTagName('tr') as $tr) {
        $cells = [];
        foreach ($tr->childNodes as $cell) {
            if (!($cell instanceof DOMElement)) continue;
            $tag = strtolower($cell->tagName);
            if ($tag !== 'td' && $tag !== 'th') continue;
            $cells[] = trim(preg_replace('/\s+/', ' ', $cell->textContent));
        }
        if (!$cells) continue;
        if ($headers === null) { $headers = $cells; continue; }
        if (count(array_filter($cells, fn($c) => $c !== '')) === 0) continue;
        $rows[] = $cells;
        if (count($rows) >= 5000) break;
    }
    if ($headers === null) throw new Exception('No header row found in the table.');
    return [$headers, $rows];
}

/**
 * Parse an "Excel 2003 XML" / SpreadsheetML file (urn:schemas-microsoft-com:office:spreadsheet).
 * These start with <?xml …?> and contain <Workbook><Worksheet><Table><Row><Cell><Data>.
 * Handles sparse rows via the ss:Index attribute.
 */
function imp_parse_spreadsheetml(string $path): array {
    $content = file_get_contents($path);
    if ($content === false || trim($content) === '') throw new Exception('The file is empty.');
    $content = imp_utf8($content);

    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($content);
    libxml_clear_errors();
    if (!$xml) throw new Exception('Could not parse the Excel XML file. Try saving it as CSV.');

    $ns = 'urn:schemas-microsoft-com:office:spreadsheet';

    // Navigate Workbook → (first) Worksheet → Table without xpath (robust with default ns).
    $table = null;
    foreach ($xml->children($ns) as $wsName => $ws) {
        if ($wsName !== 'Worksheet') continue;
        foreach ($ws->children($ns) as $tName => $t) {
            if ($tName === 'Table') { $table = $t; break 2; }
        }
    }
    if ($table === null) throw new Exception('No data table found in the Excel XML file.');

    $headers = null;
    $rows = [];
    foreach ($table->children($ns) as $rName => $row) {
        if ($rName !== 'Row') continue;
        $cells = [];
        $col = 0; // 0-based running column position
        foreach ($row->children($ns) as $name => $cell) {
            if ($name !== 'Cell') continue;
            $attrs = $cell->attributes($ns);
            if (isset($attrs['Index'])) $col = (int) $attrs['Index'] - 1; // ss:Index is 1-based
            $data = $cell->children($ns)->Data;
            $cells[$col] = $data !== null && count($data) ? trim((string) $data) : '';
            $col++;
        }
        if (!$cells) continue;
        $max = max(array_keys($cells));
        $dense = [];
        for ($i = 0; $i <= $max; $i++) $dense[$i] = $cells[$i] ?? '';

        if ($headers === null) { $headers = array_map(fn($c) => trim((string) $c), $dense); continue; }
        if (count(array_filter($dense, fn($c) => trim((string) $c) !== '')) === 0) continue;
        $rows[] = $dense;
        if (count($rows) >= 5000) break;
    }
    if ($headers === null) throw new Exception('No header row found in the Excel XML file.');
    return [$headers, $rows];
}

/** Column-letters (A, B, AA…) of an A1 cell ref → 0-based index. */
function imp_xlsx_col(string $ref): int {
    if (!preg_match('/^([A-Z]+)/', $ref, $m)) return 0;
    $n = 0;
    foreach (str_split($m[1]) as $ch) $n = $n * 26 + (ord($ch) - 64);
    return $n - 1;
}

/** Flatten a shared-string / inline-string <si> element to plain text. */
function imp_xlsx_text($si): string {
    if (isset($si->t)) return (string) $si->t;
    $txt = '';
    if (isset($si->r)) foreach ($si->r as $r) $txt .= (string) $r->t;
    return $txt;
}

/**
 * Read all entries of an xlsx (zip) file as [entryName => uncompressedContent].
 * Uses ext/zip (ZipArchive) when present, otherwise a dependency-free reader
 * that only needs zlib's gzinflate() — so .xlsx works even on hosts without
 * the zip extension enabled.
 */
function imp_xlsx_entries(string $path): array {
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($path) === true) {
            $out = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
            }
            $zip->close();
            if ($out) return $out;
        }
    }
    return imp_zip_read_all($path);
}

/** Dependency-free ZIP reader (central-directory based). Returns [name => content]. */
function imp_zip_read_all(string $path): array {
    if (!function_exists('gzinflate')) {
        throw new Exception('This server cannot read .xlsx files (no zip/zlib support). Please save the file as CSV and upload that.');
    }
    $data = file_get_contents($path);
    if ($data === false) throw new Exception('Could not read the uploaded file.');
    $size = strlen($data);

    // Locate End Of Central Directory record (signature PK\x05\x06)
    $eocd = -1;
    $min  = max(0, $size - 65557); // 22-byte EOCD + up to 65535-byte comment
    for ($i = $size - 22; $i >= $min; $i--) {
        if (substr($data, $i, 4) === "PK\x05\x06") { $eocd = $i; break; }
    }
    if ($eocd < 0) throw new Exception('The .xlsx file looks corrupted (no zip directory). Try re-saving it.');

    $cdCount  = unpack('v', substr($data, $eocd + 10, 2))[1];
    $cdOffset = unpack('V', substr($data, $eocd + 16, 4))[1];

    $entries = [];
    $p = $cdOffset;
    for ($n = 0; $n < $cdCount; $n++) {
        if (substr($data, $p, 4) !== "PK\x01\x02") break; // central directory header
        $method   = unpack('v', substr($data, $p + 10, 2))[1];
        $compSize = unpack('V', substr($data, $p + 20, 4))[1];
        $nameLen  = unpack('v', substr($data, $p + 28, 2))[1];
        $extraLen = unpack('v', substr($data, $p + 30, 2))[1];
        $cmtLen   = unpack('v', substr($data, $p + 32, 2))[1];
        $localOff = unpack('V', substr($data, $p + 42, 4))[1];
        $name     = substr($data, $p + 46, $nameLen);

        if (substr($data, $localOff, 4) === "PK\x03\x04") { // local file header
            $lNameLen  = unpack('v', substr($data, $localOff + 26, 2))[1];
            $lExtraLen = unpack('v', substr($data, $localOff + 28, 2))[1];
            $start = $localOff + 30 + $lNameLen + $lExtraLen;
            $comp  = substr($data, $start, $compSize);
            if ($method === 0) {
                $entries[$name] = $comp;                       // stored
            } elseif ($method === 8) {
                $entries[$name] = @gzinflate($comp);           // deflated
            }
        }
        $p += 46 + $nameLen + $extraLen + $cmtLen;
    }
    if (!$entries) throw new Exception('Could not read any data from the .xlsx file. Try saving it as CSV.');
    return $entries;
}

/** Minimal XLSX reader (SimpleXML over the extracted zip entries). */
function imp_parse_xlsx(string $path): array {
    $entries = imp_xlsx_entries($path);

    // Shared strings table
    $shared = [];
    if (isset($entries['xl/sharedStrings.xml'])) {
        $xml = @simplexml_load_string($entries['xl/sharedStrings.xml']);
        if ($xml) foreach ($xml->si as $si) $shared[] = imp_xlsx_text($si);
    }

    // First worksheet
    $sheetXml = $entries['xl/worksheets/sheet1.xml'] ?? null;
    if ($sheetXml === null) {
        foreach ($entries as $name => $content) {
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name)) { $sheetXml = $content; break; }
        }
    }
    if (!$sheetXml) throw new Exception('No worksheet found inside the .xlsx file.');

    $xml = @simplexml_load_string($sheetXml);
    if (!$xml) throw new Exception('Could not parse the .xlsx worksheet.');

    $all = [];
    foreach ($xml->sheetData->row as $row) {
        $cells = [];
        $maxCol = -1;
        foreach ($row->c as $c) {
            $col  = imp_xlsx_col((string) $c['r']);
            $type = (string) $c['t'];
            if ($type === 's') {
                $val = $shared[(int) $c->v] ?? '';
            } elseif ($type === 'inlineStr') {
                $val = imp_xlsx_text($c->is);
            } else {
                $val = (string) $c->v;
            }
            $cells[$col] = imp_utf8($val);
            if ($col > $maxCol) $maxCol = $col;
        }
        $dense = [];
        for ($i = 0; $i <= $maxCol; $i++) $dense[$i] = $cells[$i] ?? '';
        $all[] = $dense;
    }

    $headers = array_shift($all) ?? [];
    $headers = array_map(fn($c) => trim((string) $c), $headers);

    $rows = [];
    foreach ($all as $r) {
        if (count(array_filter($r, fn($c) => trim((string) $c) !== '')) === 0) continue;
        $rows[] = $r;
        if (count($rows) >= 5000) break;
    }
    return [$headers, $rows];
}

/** Guess which header index maps to each core lead field. Returns field => index-string. */
function imp_auto_map(array $headers): array {
    $map = ['name' => '', 'phone' => '', 'email' => '', 'company' => '', 'city' => '', 'created_at' => '', 'external_id' => ''];
    foreach ($headers as $i => $h) {
        $n = imp_norm($h);
        $i = (string) $i;
        $set = function ($f) use (&$map, $i) { if ($map[$f] === '') $map[$f] = $i; };

        if ($n === 'id')                                                      $set('external_id');
        if (preg_match('/created_time|created_at|^date$|timestamp|date_time/', $n)) $set('created_at');

        if (preg_match('/full_name|^name$|your_name|your_good_name|contact_name|customer_name|naam/', $n)) $set('name');
        elseif (preg_match('/^email$|email|e_mail|mail_id/', $n))             $set('email');
        elseif (preg_match('/work_phone|phone|mobile|whatsapp|contact_number|^cell$/', $n)) $set('phone');
        elseif (preg_match('/company|business_name|^firm$|organi[sz]ation/', $n)) $set('company');
        elseif (preg_match('/^city$|^town$|^location$/', $n))                 $set('city');
    }
    return $map;
}

/** Clean a phone value (strip Meta's "p:" prefix). */
function imp_clean_phone($v): string {
    return trim(preg_replace('/^p:/i', '', trim((string) $v)));
}

/** Parse any date string to MySQL DATETIME, or null if unparseable. */
function imp_parse_dt($v): ?string {
    $v = trim((string) $v);
    if ($v === '') return null;
    $ts = strtotime($v);
    return $ts === false ? null : date('Y-m-d H:i:s', $ts);
}

/** Build a readable requirement/notes block from the non-core answer columns. */
function imp_build_requirement(array $headers, array $row, array $skipIdx, array $meta): string {
    $lines = [];
    foreach ($headers as $i => $h) {
        if (isset($skipIdx[$i])) continue;
        if (in_array(imp_norm($h), $meta, true)) continue;
        $val = trim((string) ($row[$i] ?? ''));
        if ($val === '') continue;
        $label = ucwords(trim(preg_replace('/[_\s]+/', ' ', $h)));
        $lines[] = $label . ': ' . $val;
    }
    return implode("\n", $lines);
}

/** Look up (or create) a lead source by name; returns its id or null. */
function imp_get_or_create_source(string $name): ?int {
    $name = trim($name);
    if ($name === '') return null;
    $st = db()->prepare('SELECT id FROM lead_sources WHERE name = ? LIMIT 1');
    $st->execute([$name]);
    $id = $st->fetchColumn();
    if ($id) return (int) $id;
    db()->prepare('INSERT INTO lead_sources (name) VALUES (?)')->execute([$name]);
    return (int) db()->lastInsertId();
}

/** Ensure leads.external_id exists (one-time, idempotent ALTER). */
function imp_ensure_external_id(): void {
    $dbname = $GLOBALS['CONFIG']['db']['name'];
    $st = db()->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'external_id'"
    );
    $st->execute([$dbname]);
    if ((int) $st->fetchColumn() === 0) {
        db()->exec("ALTER TABLE leads ADD COLUMN external_id VARCHAR(64) NULL, ADD INDEX idx_leads_external (external_id)");
    }
}

// ==========================================================
//  Request handling
// ==========================================================

$stage = 'upload';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    // ---- Cancel: drop staged data ----
    if ($action === 'cancel') {
        unset($_SESSION['import_stage']);
        flash('info', 'Import cancelled.');
        redirect('lead-import.php');
    }

    // ---- Step 1: upload + parse ----
    if ($action === 'upload') {
        try {
            if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                $code = $_FILES['file']['error'] ?? -1;
                if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
                    throw new Exception('File is too large for the server upload limit.');
                }
                throw new Exception('Please choose a file to upload.');
            }
            $tmp = $_FILES['file']['tmp_name'];

            // Detect the real format by its content (extension can lie).
            $fh   = fopen($tmp, 'rb');
            $head = fread($fh, 2048);
            fclose($fh);

            if (strncmp($head, "PK", 2) === 0) {
                // .xlsx (and modern Excel) — a ZIP package
                [$headers, $rows] = imp_parse_xlsx($tmp);
            } elseif (strncmp($head, "\xD0\xCF\x11\xE0", 4) === 0) {
                // Old binary Excel (.xls / BIFF) — can't be read directly
                throw new Exception('This is an old Excel ".xls" (binary) file, which can\'t be read directly. Open it in Excel or Google Sheets and choose "Save As → CSV" (or .xlsx), then upload that file.');
            } elseif (stripos($head, 'office:spreadsheet') !== false || stripos($head, '<workbook') !== false) {
                // Excel 2003 XML (SpreadsheetML) saved with a .xls extension
                [$headers, $rows] = imp_parse_spreadsheetml($tmp);
            } elseif (preg_match('/<table|<html|<tr[\s>]/i', $head)) {
                // An HTML table saved with a .xls/.html extension
                [$headers, $rows] = imp_parse_html_table($tmp);
            } else {
                // Plain text: CSV, or tab-separated saved as .xls
                [$headers, $rows] = imp_parse_csv($tmp);
            }

            if (!$headers || !$rows) throw new Exception('No data rows found in the file.');

            $_SESSION['import_stage'] = [
                'filename' => $_FILES['file']['name'],
                'headers'  => $headers,
                'rows'     => $rows,
            ];
            flash('success', count($rows) . ' row(s) read from "' . $_FILES['file']['name'] . '". Review the mapping below, then import.');
        } catch (Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('lead-import.php');
    }

    // ---- Step 2: import ----
    if ($action === 'import') {
        $staged = $_SESSION['import_stage'] ?? null;
        try {
            if (!$staged) throw new Exception('Nothing staged to import. Please upload a file first.');

            $headers = $staged['headers'];
            $rows    = $staged['rows'];

            $mi = fn($k) => ($_POST[$k] ?? '') !== '' && ctype_digit((string) $_POST[$k]) ? (int) $_POST[$k] : null;
            $mapName    = $mi('map_name');
            $mapPhone   = $mi('map_phone');
            $mapEmail   = $mi('map_email');
            $mapCompany = $mi('map_company');
            $mapCity    = $mi('map_city');
            $mapCreated = $mi('map_created_at');
            $mapExtId   = $mi('map_external_id');
            $buildReq   = isset($_POST['build_requirement']);

            // Source
            $sourceRaw = $_POST['source'] ?? '';
            if (strpos($sourceRaw, 'create:') === 0) {
                $sourceId = imp_get_or_create_source(substr($sourceRaw, 7));
            } elseif (ctype_digit((string) $sourceRaw)) {
                $sourceId = (int) $sourceRaw;
            } else {
                $sourceId = null;
            }

            // Status (default: first active)
            $statusId = ($_POST['status_id'] ?? '') !== '' && ctype_digit((string) $_POST['status_id'])
                ? (int) $_POST['status_id'] : null;
            if ($statusId === null) {
                $statusId = (int) db()->query(
                    'SELECT id FROM lead_statuses WHERE is_active = 1 ORDER BY sort_order ASC, id ASC LIMIT 1'
                )->fetchColumn() ?: null;
            }

            $assignedTo = ($_POST['assigned_to'] ?? '') !== '' && ctype_digit((string) $_POST['assigned_to'])
                ? (int) $_POST['assigned_to'] : null;

            imp_ensure_external_id();

            // Pre-load existing external ids (only if we have an id column to dedupe on)
            $existing = [];
            if ($mapExtId !== null) {
                $ids = [];
                foreach ($rows as $r) {
                    $v = trim((string) ($r[$mapExtId] ?? ''));
                    if ($v !== '') $ids[$v] = true;
                }
                foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $st = db()->prepare("SELECT external_id FROM leads WHERE external_id IN ($ph)");
                    $st->execute($chunk);
                    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $eid) $existing[$eid] = true;
                }
            }

            // Columns to exclude from the auto-built requirement
            $skipIdx = [];
            foreach ([$mapName, $mapPhone, $mapEmail, $mapCompany, $mapCity, $mapCreated, $mapExtId] as $idx) {
                if ($idx !== null) $skipIdx[$idx] = true;
            }
            $meta = imp_meta_cols();

            $ins = db()->prepare(
                'INSERT INTO leads
                 (name, phone, email, company, city, requirement, source_id, status_id, assigned_to, external_id, created_by, created_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
            );
            $hist = db()->prepare(
                'INSERT INTO lead_status_history (lead_id, from_status_id, to_status_id, changed_by) VALUES (?,?,?,?)'
            );

            $inserted = 0; $skipped = 0; $errors = 0;
            $seen = [];
            $now  = date('Y-m-d H:i:s');
            $uid  = (int) $me['id'];

            db()->beginTransaction();
            foreach ($rows as $r) {
                $cell = fn($idx) => $idx === null ? '' : trim((string) ($r[$idx] ?? ''));

                // De-dup by external id
                $extId = $cell($mapExtId);
                if ($extId !== '') {
                    if (isset($existing[$extId]) || isset($seen[$extId])) { $skipped++; continue; }
                    $seen[$extId] = true;
                }

                $name    = $cell($mapName);
                $phone   = imp_clean_phone($cell($mapPhone));
                $email   = $cell($mapEmail);
                $company = $cell($mapCompany);
                $city    = $cell($mapCity);

                // Name is required → fall back gracefully
                if ($name === '') $name = $company ?: ($email ?: ($phone ?: 'Unknown Lead'));
                if (mb_strlen($name) > 150) $name = mb_substr($name, 0, 150);

                $requirement = $buildReq ? imp_build_requirement($headers, $r, $skipIdx, $meta) : '';

                $createdAt = $mapCreated !== null ? imp_parse_dt($r[$mapCreated] ?? '') : null;
                $createdAt = $createdAt ?: $now;

                try {
                    $ins->execute([
                        $name, ($phone ?: null), ($email ?: null), ($company ?: null), ($city ?: null),
                        ($requirement ?: null), $sourceId, $statusId, $assignedTo,
                        ($extId !== '' ? $extId : null), $uid, $createdAt,
                    ]);
                    $newId = (int) db()->lastInsertId();
                    if ($statusId !== null) $hist->execute([$newId, null, $statusId, $uid]);
                    $inserted++;
                } catch (Throwable $e) {
                    $errors++;
                }
            }
            db()->commit();

            unset($_SESSION['import_stage']);
            $msg = "Import complete: {$inserted} added";
            if ($skipped) $msg .= ", {$skipped} skipped (duplicate id)";
            if ($errors)  $msg .= ", {$errors} failed";
            $msg .= '.';
            flash($errors ? 'warning' : 'success', $msg);
            redirect('leads.php');

        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            flash('danger', 'Import failed: ' . $e->getMessage());
            redirect('lead-import.php');
        }
    }
}

// ==========================================================
//  Render
// ==========================================================

$staged = $_SESSION['import_stage'] ?? null;
if ($staged) $stage = 'map';

$statuses = active_statuses();
$users    = active_users();
$sources  = active_sources();

// Pick a sensible default source for the dropdown
$fbSourceId = null;
foreach ($sources as $s) {
    if (preg_match('/facebook|meta|lead\s*ad/i', $s['name'])) { $fbSourceId = (int) $s['id']; break; }
}

$active = 'leads';
$title  = 'Import Leads';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div>
    <h4 class="mb-0">Import Leads</h4>
    <span class="text-muted small">Bulk-import from a Facebook / Meta lead export (CSV or XLSX)</span>
  </div>
  <a href="<?= url('leads.php') ?>" class="btn btn-sm btn-light"><i class="bi bi-arrow-left"></i> Back to Leads</a>
</div>

<?php if ($stage === 'upload'): ?>

  <div class="card">
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="upload">
      <div class="card-body">
        <div class="mb-3">
          <label class="form-label small">Lead file <span class="text-danger">*</span></label>
          <input type="file" name="file" accept=".csv,.xlsx,.xls,.txt" required class="form-control">
          <div class="form-text">
            Upload your Meta / Facebook lead export — <code>.csv</code>, <code>.xlsx</code>, or <code>.xls</code> all work.
            The first row must be the column headers (id, created_time, full_name, phone, email, …).
            <br>If an old binary <code>.xls</code> is rejected, open it in Excel / Google Sheets and use <strong>Save As → CSV</strong>.
          </div>
        </div>
        <div class="alert alert-secondary small mb-0">
          <i class="bi bi-info-circle"></i>
          Rows are matched by the <strong>id</strong> column — re-uploading the same export will
          skip leads that were already imported, and only add new ones.
        </div>
      </div>
      <div class="card-footer text-end">
        <button class="btn btn-primary"><i class="bi bi-upload"></i> Upload &amp; Preview</button>
      </div>
    </form>
  </div>

<?php else:
  $headers = $staged['headers'];
  $rows    = $staged['rows'];
  $auto    = imp_auto_map($headers);

  // Build a small preview using the auto-map
  $skipIdx = [];
  foreach ($auto as $k => $v) if ($v !== '') $skipIdx[(int) $v] = true;
  $meta = imp_meta_cols();

  // Helper to render a column-picker <select>
  $field_select = function (string $name, string $selected) use ($headers) {
      $out = '<select name="' . e($name) . '" class="form-select form-select-sm">';
      $out .= '<option value="">— none —</option>';
      foreach ($headers as $i => $h) {
          $label = $h === '' ? '(column ' . ($i + 1) . ')' : $h;
          $sel = (string) $i === $selected ? ' selected' : '';
          $out .= '<option value="' . $i . '"' . $sel . '>' . e($label) . '</option>';
      }
      return $out . '</select>';
  };
?>

  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="import">

    <div class="card mb-3">
      <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-diagram-3"></i> Column mapping</span>
        <span class="text-muted small"><?= e($staged['filename']) ?> · <?= number_format(count($rows)) ?> rows</span>
      </div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label small">Name</label>
            <?= $field_select('map_name', $auto['name']) ?>
          </div>
          <div class="col-md-4">
            <label class="form-label small">Phone</label>
            <?= $field_select('map_phone', $auto['phone']) ?>
          </div>
          <div class="col-md-4">
            <label class="form-label small">Email</label>
            <?= $field_select('map_email', $auto['email']) ?>
          </div>
          <div class="col-md-4">
            <label class="form-label small">Company</label>
            <?= $field_select('map_company', $auto['company']) ?>
          </div>
          <div class="col-md-4">
            <label class="form-label small">City</label>
            <?= $field_select('map_city', $auto['city']) ?>
          </div>
          <div class="col-md-4">
            <label class="form-label small">Created date</label>
            <?= $field_select('map_created_at', $auto['created_at']) ?>
          </div>
          <div class="col-md-4">
            <label class="form-label small">Unique ID (for duplicate skip)</label>
            <?= $field_select('map_external_id', $auto['external_id']) ?>
            <div class="form-text">Rows whose ID already exists are skipped.</div>
          </div>
          <div class="col-md-8 d-flex align-items-end">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="build_requirement" id="buildReq" checked>
              <label class="form-check-label small" for="buildReq">
                Put the remaining answer columns (service, budget, etc.) into each lead's
                <strong>Requirement / Notes</strong>.
              </label>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="card mb-3">
      <div class="card-header"><i class="bi bi-sliders"></i> Apply to all imported leads</div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label small">Source</label>
            <select name="source" class="form-select form-select-sm">
              <option value="">— none —</option>
              <?php foreach ($sources as $s): ?>
                <option value="<?= $s['id'] ?>" <?= $fbSourceId === (int) $s['id'] ? 'selected' : '' ?>>
                  <?= e($s['name']) ?>
                </option>
              <?php endforeach; ?>
              <option value="create:Facebook Lead Ads" <?= $fbSourceId === null ? 'selected' : '' ?>>
                ➕ Create "Facebook Lead Ads"
              </option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label small">Status</label>
            <select name="status_id" class="form-select form-select-sm">
              <option value="">— Default (first active) —</option>
              <?php foreach ($statuses as $s): ?>
                <option value="<?= $s['id'] ?>"><?= e($s['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label small">Assign to</label>
            <select name="assigned_to" class="form-select form-select-sm">
              <option value="">— Unassigned —</option>
              <?php foreach ($users as $u): ?>
                <option value="<?= $u['id'] ?>"><?= e($u['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>
    </div>

    <div class="card mb-3">
      <div class="card-header"><i class="bi bi-table"></i> Preview <span class="text-muted small">(first <?= min(8, count($rows)) ?> rows, using the detected mapping)</span></div>
      <div class="table-responsive">
        <table class="table table-clean table-sm align-middle mb-0">
          <thead><tr>
            <th class="ps-3">Name</th><th>Phone</th><th>Email</th>
            <th>Company</th><th>City</th><th>Requirement</th><th>Created</th><th class="pe-3">ID</th>
          </tr></thead>
          <tbody>
            <?php foreach (array_slice($rows, 0, 8) as $r):
              $cell = fn($f) => $auto[$f] === '' ? '' : trim((string) ($r[(int) $auto[$f]] ?? ''));
              $req  = imp_build_requirement($headers, $r, $skipIdx, $meta);
            ?>
              <tr>
                <td class="ps-3"><?= e($cell('name') ?: '—') ?></td>
                <td class="small"><?= e(imp_clean_phone($cell('phone')) ?: '—') ?></td>
                <td class="small"><?= e($cell('email') ?: '—') ?></td>
                <td class="small"><?= e($cell('company') ?: '—') ?></td>
                <td class="small"><?= e($cell('city') ?: '—') ?></td>
                <td class="small text-muted" style="max-width:280px">
                  <?= nl2br(e(mb_strimwidth($req, 0, 160, '…'))) ?: '—' ?>
                </td>
                <td class="small text-muted"><?= e($cell('created_at') ?: '—') ?></td>
                <td class="small text-muted pe-3"><?= e($cell('external_id') ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="d-flex justify-content-between">
      <button type="submit" name="action" value="cancel" class="btn btn-light"
              formnovalidate>Cancel</button>
      <button type="submit" class="btn btn-primary"
              data-confirm="Import <?= number_format(count($rows)) ?> rows now?">
        <i class="bi bi-database-add"></i> Import <?= number_format(count($rows)) ?> Leads
      </button>
    </div>
  </form>

<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
