# EASYWAY WhatsApp Gateway (Baileys)

Always-on Node service that the PHP CRM panel talks to. Run this on your **VPS**
(not on shared hosting — it needs a persistent process).

## Setup (on the VPS)

```bash
# 1. Node 18+ required
node -v

# 2. Install
cd wa-gateway
npm install

# 3. Configure
cp .env.example .env
nano .env        # set API_KEY (long random), WEBHOOK_URL (your panel), PORT

# 4. Run (test)
npm start
```

`API_KEY` here **must equal** the panel's `config.php → whatsapp.api_key`.
`WEBHOOK_URL` is your panel URL + `/wa-webhook.php`.

## Keep it running 24×7 (pm2)

```bash
npm i -g pm2
pm2 start index.js --name wa-gateway
pm2 save
pm2 startup        # follow the printed command so it restarts on reboot
```

## Put it behind HTTPS (recommended)

The panel calls `http(s)://<vps>:PORT`. For production, front it with Nginx + a
domain (e.g. `wa.easywayitsolutions.com`) and Let's Encrypt SSL, then set the
panel's `whatsapp.gateway_url` to that https URL. Also restrict the port with a
firewall so only your panel/server can reach it.

## Endpoints (all require header `X-API-Key`)

| Method | Path | Purpose |
|---|---|---|
| GET  | `/health` | liveness (no auth) |
| POST | `/sessions` `{id}` | start/ensure a session |
| GET  | `/sessions` | list sessions |
| GET  | `/sessions/:id/status` | status + current QR (data URL) |
| DELETE | `/sessions/:id` | logout + wipe session |
| POST | `/sessions/:id/send` | send message (see below) |
| GET  | `/sessions/:id/chats` | chats (best-effort history) |
| GET  | `/sessions/:id/groups` | groups (live) |

### Send body
```json
{ "to": "9198XXXXXXXX", "type": "text", "text": "Hi" }
{ "to": "9198XXXXXXXX", "type": "image", "mediaUrl": "https://.../a.jpg", "caption": "..." }
{ "to": "1203...@g.us", "type": "audio", "mediaUrl": "https://.../a.mp3", "ptt": true }
```
`to` = phone (digits) for a person, or full `...@g.us` jid for a group.
Media via `mediaUrl` (public URL) or `base64`.

## Notes & limits
- Baileys is **unofficial**. Avoid aggressive bulk sending — numbers get banned.
- "Old chats" = only the **recent** history WhatsApp syncs to a linked device;
  full multi-year history is not guaranteed.
- Back up the `sessions/` folder — it holds each phone's login. Losing it means re-scanning QR.
