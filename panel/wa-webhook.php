<?php
/**
 * WhatsApp gateway webhook.
 * The Node gateway POSTs events here: qr | status | message.
 * Auth is by the shared X-API-Key header (no user session).
 */

require_once __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json');

$cfg = wa_config();
$sent = $_SERVER['HTTP_X_API_KEY'] ?? '';
if (empty($cfg['api_key']) || !hash_equals((string) $cfg['api_key'], (string) $sent)) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
}

wa_ensure_schema();

$payload = json_decode(file_get_contents('php://input'), true);
if (!is_array($payload)) { http_response_code(400); echo json_encode(['error' => 'bad payload']); exit; }

$event     = $payload['event'] ?? '';
$sessionId = (string) ($payload['sessionId'] ?? '');
$data      = $payload['data'] ?? [];

if ($sessionId === '') { echo json_encode(['ok' => true]); exit; }

// Resolve the local session row (must already exist — created from the Sessions page)
$st = db()->prepare('SELECT id FROM wa_sessions WHERE session_key = ?');
$st->execute([$sessionId]);
$sessionRowId = $st->fetchColumn();
if (!$sessionRowId) { echo json_encode(['ok' => true]); exit; } // unknown session — ignore
$sessionRowId = (int) $sessionRowId;

/** "919376...:12@s.whatsapp.net" -> "919376..." */
$jidToDigits = function (?string $jid): string {
    if (!$jid) return '';
    $jid = explode('@', $jid)[0];
    $jid = explode(':', $jid)[0];
    return preg_replace('/\D/', '', $jid);
};

try {
    if ($event === 'qr') {
        db()->prepare('UPDATE wa_sessions SET qr = ?, status = ? WHERE id = ?')
            ->execute([$data['qr'] ?? null, 'qr', $sessionRowId]);

    } elseif ($event === 'status') {
        $status = $data['status'] ?? 'disconnected';
        $phone  = $jidToDigits($data['me'] ?? '');
        if ($status === 'connected') {
            db()->prepare('UPDATE wa_sessions SET status = ?, phone = ?, qr = NULL WHERE id = ?')
                ->execute(['connected', $phone ?: null, $sessionRowId]);
        } else {
            db()->prepare('UPDATE wa_sessions SET status = ? WHERE id = ?')
                ->execute([$status, $sessionRowId]);
        }

    } elseif ($event === 'message') {
        $chat = (string) ($data['chat'] ?? '');
        $body = (string) ($data['body'] ?? '');
        $type = (string) ($data['type'] ?? 'text');
        $name = (string) ($data['pushName'] ?? '');
        $waId = (string) ($data['id'] ?? '');

        // Best-effort: link an incoming personal message to a lead by phone.
        $leadId = null;
        if (substr($chat, -strlen('@s.whatsapp.net')) === '@s.whatsapp.net') {
            $digits = $jidToDigits($chat);
            $last10 = substr($digits, -10);
            if ($last10 !== '') {
                $ls = db()->prepare("SELECT id FROM leads WHERE phone LIKE ? ORDER BY id DESC LIMIT 1");
                $ls->execute(['%' . $last10]);
                $leadId = $ls->fetchColumn() ?: null;
            }
        }

        db()->prepare(
            'INSERT INTO wa_messages
             (session_id, direction, chat_jid, counterpart, push_name, type, body, wa_message_id, lead_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        )->execute([
            $sessionRowId, 'in', $chat, $data['from'] ?? $chat, $name ?: null,
            $type, $body, $waId ?: null, $leadId ?: null,
        ]);
    }
} catch (Throwable $e) {
    error_log('wa-webhook error: ' . $e->getMessage());
}

echo json_encode(['ok' => true]);
