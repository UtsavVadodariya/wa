<?php
/**
 * WhatsApp gateway client + schema.
 * The panel never talks to WhatsApp directly — it calls the Node "WA gateway"
 * (Baileys) running on the VPS over HTTP, using a shared secret.
 */

function wa_config(): array {
    return $GLOBALS['CONFIG']['whatsapp'] ?? [];
}

/** True when a gateway URL + key are configured. */
function wa_enabled(): bool {
    $c = wa_config();
    return !empty($c['gateway_url']) && !empty($c['api_key']);
}

/**
 * Call the gateway. Returns:
 *   ['ok'=>bool, 'code'=>int, 'data'=>array|null, 'error'=>string|null]
 */
function wa_api(string $method, string $path, ?array $body = null, int $timeout = 25): array {
    $c = wa_config();
    if (empty($c['gateway_url'])) {
        return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'WhatsApp gateway not configured.'];
    }
    $url = rtrim($c['gateway_url'], '/') . '/' . ltrim($path, '/');

    $ch = curl_init($url);
    $headers = ['X-API-Key: ' . ($c['api_key'] ?? ''), 'Accept: application/json'];

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'Gateway unreachable: ' . $err];
    }
    $data = json_decode($raw, true);
    $ok   = $code >= 200 && $code < 300;
    return [
        'ok'    => $ok,
        'code'  => $code,
        'data'  => is_array($data) ? $data : null,
        'error' => $ok ? null : (is_array($data) && isset($data['error']) ? $data['error'] : ('HTTP ' . $code)),
    ];
}

/**
 * Normalize a raw phone to WhatsApp digits (no +, no spaces).
 * Bare 10-digit numbers are assumed to be Indian (+91).
 */
function wa_normalize_phone(string $raw): string {
    $d = preg_replace('/\D/', '', $raw);
    if (strlen($d) === 10) $d = '91' . $d;          // local Indian number
    if (strlen($d) === 11 && $d[0] === '0') $d = '91' . substr($d, 1);
    return $d;
}

/** Convert a phone (or pass-through a jid) to a WhatsApp jid. */
function wa_to_jid(string $phoneOrJid): string {
    if (strpos($phoneOrJid, '@') !== false) return $phoneOrJid;     // already a jid
    return wa_normalize_phone($phoneOrJid) . '@s.whatsapp.net';
}

/** Create the WhatsApp tables if they don't exist yet (idempotent). */
function wa_ensure_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;

    db()->exec("
    CREATE TABLE IF NOT EXISTS wa_sessions (
        id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
        session_key VARCHAR(64)  NOT NULL,
        label       VARCHAR(100) NOT NULL,
        phone       VARCHAR(32)  NULL,
        status      VARCHAR(20)  NOT NULL DEFAULT 'connecting',
        qr          MEDIUMTEXT   NULL,
        created_by  INT UNSIGNED NULL,
        created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_wa_session_key (session_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    db()->exec("
    CREATE TABLE IF NOT EXISTS wa_messages (
        id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
        session_id    INT UNSIGNED NULL,
        direction     ENUM('in','out') NOT NULL,
        chat_jid      VARCHAR(80)  NOT NULL,
        counterpart   VARCHAR(80)  NULL,
        push_name     VARCHAR(150) NULL,
        type          VARCHAR(30)  NOT NULL DEFAULT 'text',
        body          TEXT         NULL,
        media_url     VARCHAR(500) NULL,
        wa_message_id VARCHAR(80)  NULL,
        status        VARCHAR(20)  NULL,
        lead_id       INT UNSIGNED NULL,
        created_by    INT UNSIGNED NULL,
        created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_wa_msg_session (session_id),
        KEY idx_wa_msg_chat (chat_jid),
        KEY idx_wa_msg_lead (lead_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    db()->exec("
    CREATE TABLE IF NOT EXISTS wa_templates (
        id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
        name       VARCHAR(120) NOT NULL,
        type       VARCHAR(20)  NOT NULL DEFAULT 'text',
        body       TEXT         NULL,
        media_url  VARCHAR(500) NULL,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    db()->exec("
    CREATE TABLE IF NOT EXISTS wa_campaigns (
        id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
        session_id  INT UNSIGNED NULL,
        name        VARCHAR(150) NOT NULL,
        message     TEXT         NULL,
        media_url   VARCHAR(500) NULL,
        template_id INT UNSIGNED NULL,
        status      VARCHAR(20)  NOT NULL DEFAULT 'draft',
        total       INT NOT NULL DEFAULT 0,
        sent        INT NOT NULL DEFAULT 0,
        failed      INT NOT NULL DEFAULT 0,
        created_by  INT UNSIGNED NULL,
        created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    db()->exec("
    CREATE TABLE IF NOT EXISTS wa_campaign_targets (
        id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
        campaign_id INT UNSIGNED NOT NULL,
        chat_jid    VARCHAR(80)  NOT NULL,
        name        VARCHAR(150) NULL,
        status      VARCHAR(20)  NOT NULL DEFAULT 'pending',
        error       VARCHAR(255) NULL,
        sent_at     DATETIME     NULL,
        PRIMARY KEY (id),
        KEY idx_wa_ct_campaign (campaign_id),
        KEY idx_wa_ct_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Fetch a session row by id (int) — convenience. */
function wa_session(int $id): ?array {
    $st = db()->prepare('SELECT * FROM wa_sessions WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

/** All connected sessions, for dropdowns. */
function wa_connected_sessions(): array {
    return db()->query(
        "SELECT * FROM wa_sessions WHERE status = 'connected' ORDER BY label"
    )->fetchAll();
}

/**
 * Send one message via a session and log it to wa_messages.
 * $msg keys: type (text|image|video|audio|document), text, caption,
 *            mediaUrl, base64, mimetype, filename, ptt.
 * Returns the wa_api() result array.
 */
function wa_send_message(array $session, string $to, array $msg, ?int $leadId = null, ?int $userId = null): array {
    $type    = $msg['type'] ?? 'text';
    $payload = ['to' => (strpos($to, '@') !== false ? $to : wa_normalize_phone($to)), 'type' => $type];
    foreach (['text', 'caption', 'mediaUrl', 'base64', 'mimetype', 'filename', 'ptt'] as $k) {
        if (isset($msg[$k]) && $msg[$k] !== '' && $msg[$k] !== null) $payload[$k] = $msg[$k];
    }

    $res = wa_api('POST', "/sessions/{$session['session_key']}/send", $payload);

    db()->prepare(
        'INSERT INTO wa_messages
         (session_id, direction, chat_jid, type, body, media_url, wa_message_id, status, lead_id, created_by, created_at)
         VALUES (?, "out", ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    )->execute([
        (int) $session['id'],
        (strpos($to, '@') !== false ? $to : wa_to_jid($to)),
        $type,
        $msg['text'] ?? ($msg['caption'] ?? null),
        $msg['mediaUrl'] ?? null,
        $res['ok'] ? ($res['data']['id'] ?? null) : null,
        $res['ok'] ? 'sent' : 'failed',
        $leadId, $userId,
    ]);

    return $res;
}

/** Fetch chats and/or groups from the gateway for a session. */
function wa_fetch_chats(array $session): array {
    $r = wa_api('GET', "/sessions/{$session['session_key']}/chats");
    return ($r['ok'] && isset($r['data']['chats'])) ? $r['data']['chats'] : [];
}
function wa_fetch_groups(array $session): array {
    $r = wa_api('GET', "/sessions/{$session['session_key']}/groups");
    return ($r['ok'] && isset($r['data']['groups'])) ? $r['data']['groups'] : [];
}
