/**
 * EASYWAY WhatsApp Gateway (Baileys)
 * ----------------------------------
 * A small always-on Node service that the PHP panel talks to over HTTP.
 *  - Multiple sessions (one per connected phone), each with its own auth state.
 *  - QR pairing, send text/image/video/audio/document, list chats + groups.
 *  - Pushes events (qr / status / incoming message) back to the panel webhook.
 *
 * Every request must carry header  X-API-Key: <API_KEY>  (matches panel config).
 *
 * NOTE: Baileys is an UNOFFICIAL WhatsApp client. Heavy bulk messaging can get a
 * number banned — the panel applies rate-limits for campaigns.
 */

import 'dotenv/config';
import fs from 'fs';
import path from 'path';
import express from 'express';
import pino from 'pino';
import QRCode from 'qrcode';
import axios from 'axios';
import makeWASocket, {
  useMultiFileAuthState,
  fetchLatestBaileysVersion,
  makeCacheableSignalKeyStore,
  DisconnectReason,
} from '@whiskeysockets/baileys';

const PORT        = process.env.PORT || 3000;
const API_KEY     = process.env.API_KEY || '';
const WEBHOOK_URL = process.env.WEBHOOK_URL || '';
const SESS_DIR    = process.env.SESS_DIR || './sessions';

if (!API_KEY) { console.error('FATAL: API_KEY is not set in .env'); process.exit(1); }
fs.mkdirSync(SESS_DIR, { recursive: true });

const logger = pino({ level: 'warn' });

/** sessionId -> { sock, status, qr, me, chats:Map, startedAt } */
const sessions = new Map();

// ---------- helpers ----------

function normalizeJid(to) {
  if (!to) return null;
  if (to.includes('@')) return to;              // already a jid (user or group)
  const digits = String(to).replace(/\D/g, '');
  return digits ? `${digits}@s.whatsapp.net` : null;
}

function mediaSource({ mediaUrl, base64 }) {
  if (base64) return Buffer.from(base64, 'base64');
  if (mediaUrl) return { url: mediaUrl };
  return null;
}

function upsertChat(s, jid, name, ts) {
  if (!jid || jid === 'status@broadcast' || jid.endsWith('@broadcast')) return;
  const isGroup = jid.endsWith('@g.us');
  const ex = s.chats.get(jid) || {};
  s.chats.set(jid, {
    id: jid,
    name: name || ex.name || '',
    isGroup,
    t: Math.max(ex.t || 0, Number(ts) || 0),
  });
}

async function webhook(event, sessionId, data) {
  if (!WEBHOOK_URL) return;
  try {
    await axios.post(WEBHOOK_URL, { event, sessionId, data },
      { headers: { 'X-API-Key': API_KEY }, timeout: 10000 });
  } catch (e) {
    logger.warn(`webhook ${event} failed: ${e.message}`);
  }
}

// ---------- session lifecycle ----------

async function startSession(sessionId) {
  const existing = sessions.get(sessionId);
  if (existing && (existing.status === 'connected' || existing.status === 'connecting')) {
    return existing;
  }

  const authDir = path.join(SESS_DIR, sessionId.replace(/[^a-zA-Z0-9_\-]/g, '_'));
  const { state, saveCreds } = await useMultiFileAuthState(authDir);
  const { version } = await fetchLatestBaileysVersion();

  const sock = makeWASocket({
    version,
    logger,
    auth: { creds: state.creds, keys: makeCacheableSignalKeyStore(state.keys, logger) },
    browser: ['EasyWay CRM', 'Chrome', '1.0.0'],
    syncFullHistory: true,
    markOnlineOnConnect: false,
  });

  const s = sessions.get(sessionId) || { chats: new Map() };
  s.sock = sock;
  s.status = 'connecting';
  s.qr = null;
  s.me = null;
  s.startedAt = Date.now();
  sessions.set(sessionId, s);

  sock.ev.on('creds.update', saveCreds);

  sock.ev.on('connection.update', async (u) => {
    const { connection, lastDisconnect, qr } = u;

    if (qr) {
      s.status = 'qr';
      s.qr = await QRCode.toDataURL(qr);
      webhook('qr', sessionId, { qr: s.qr });
    }

    if (connection === 'open') {
      s.status = 'connected';
      s.qr = null;
      s.me = sock.user?.id || null;
      webhook('status', sessionId, { status: 'connected', me: s.me });
    }

    if (connection === 'close') {
      const code = lastDisconnect?.error?.output?.statusCode;
      const loggedOut = code === DisconnectReason.loggedOut;
      s.status = loggedOut ? 'logged_out' : 'disconnected';
      webhook('status', sessionId, { status: s.status, code });

      if (loggedOut) {
        sessions.delete(sessionId);
        try { fs.rmSync(authDir, { recursive: true, force: true }); } catch {}
      } else {
        setTimeout(() => startSession(sessionId).catch(() => {}), 3000); // auto-reconnect
      }
    }
  });

  // Build a lightweight chat list from history + live events
  sock.ev.on('messaging-history.set', ({ chats }) => {
    for (const c of chats || []) upsertChat(s, c.id, c.name || c.subject, c.conversationTimestamp);
  });
  sock.ev.on('chats.upsert', (chats) => {
    for (const c of chats || []) upsertChat(s, c.id, c.name || c.subject, c.conversationTimestamp);
  });

  sock.ev.on('messages.upsert', ({ messages, type }) => {
    for (const m of messages || []) {
      const jid = m.key?.remoteJid;
      upsertChat(s, jid, m.pushName, m.messageTimestamp);
      if (type === 'notify' && !m.key?.fromMe && jid) {
        const body = m.message?.conversation
          || m.message?.extendedTextMessage?.text
          || m.message?.imageMessage?.caption
          || m.message?.videoMessage?.caption
          || '';
        const mtype = Object.keys(m.message || { unknown: 1 })[0] || 'unknown';
        webhook('message', sessionId, {
          id: m.key.id, chat: jid, from: m.key.participant || jid,
          fromMe: false, pushName: m.pushName || '', type: mtype, body,
          timestamp: Number(m.messageTimestamp) || 0,
        });
      }
    }
  });

  return s;
}

// ---------- HTTP API ----------

const app = express();
app.use(express.json({ limit: '30mb' }));

// auth
app.use((req, res, next) => {
  if (req.path === '/health') return next();
  if (req.get('X-API-Key') !== API_KEY) return res.status(401).json({ error: 'unauthorized' });
  next();
});

app.get('/health', (_req, res) => res.json({ ok: true, sessions: sessions.size }));

// start / ensure a session
app.post('/sessions', async (req, res) => {
  const id = String(req.body.id || '').trim();
  if (!id) return res.status(400).json({ error: 'id required' });
  try {
    const s = await startSession(id);
    res.json({ ok: true, id, status: s.status });
  } catch (e) {
    res.status(500).json({ error: e.message });
  }
});

// list sessions
app.get('/sessions', (_req, res) => {
  const out = [];
  for (const [id, s] of sessions) out.push({ id, status: s.status, me: s.me });
  res.json({ ok: true, sessions: out });
});

// status (+ qr) of one session
app.get('/sessions/:id/status', (req, res) => {
  const s = sessions.get(req.params.id);
  if (!s) return res.json({ ok: true, status: 'none', qr: null, me: null });
  res.json({ ok: true, status: s.status, qr: s.qr, me: s.me });
});

// logout / delete a session
app.delete('/sessions/:id', async (req, res) => {
  const s = sessions.get(req.params.id);
  try { await s?.sock?.logout(); } catch {}
  sessions.delete(req.params.id);
  const authDir = path.join(SESS_DIR, req.params.id.replace(/[^a-zA-Z0-9_\-]/g, '_'));
  try { fs.rmSync(authDir, { recursive: true, force: true }); } catch {}
  res.json({ ok: true });
});

// send a message
app.post('/sessions/:id/send', async (req, res) => {
  const s = sessions.get(req.params.id);
  if (!s || s.status !== 'connected') return res.status(409).json({ error: 'session not connected' });

  const { to, type = 'text', text, caption, mediaUrl, base64, mimetype, filename, ptt } = req.body;
  const jid = normalizeJid(to);
  if (!jid) return res.status(400).json({ error: 'invalid recipient' });

  let content;
  try {
    switch (type) {
      case 'text':     content = { text: text || '' }; break;
      case 'image':    content = { image: mediaSource(req.body), caption }; break;
      case 'video':    content = { video: mediaSource(req.body), caption }; break;
      case 'audio':    content = { audio: mediaSource(req.body), mimetype: mimetype || 'audio/mp4', ptt: !!ptt }; break;
      case 'document': content = { document: mediaSource(req.body), mimetype: mimetype || 'application/octet-stream', fileName: filename || 'file', caption }; break;
      default: return res.status(400).json({ error: 'unknown type' });
    }
    if (type !== 'text' && !content[type]) return res.status(400).json({ error: 'media missing (mediaUrl or base64)' });

    const sent = await s.sock.sendMessage(jid, content);
    res.json({ ok: true, id: sent?.key?.id || null, to: jid });
  } catch (e) {
    res.status(500).json({ error: e.message });
  }
});

// list chats (best-effort, from history + live)
app.get('/sessions/:id/chats', (req, res) => {
  const s = sessions.get(req.params.id);
  if (!s) return res.status(404).json({ error: 'no session' });
  const chats = [...s.chats.values()].sort((a, b) => b.t - a.t);
  res.json({ ok: true, chats });
});

// list groups (authoritative, fetched live)
app.get('/sessions/:id/groups', async (req, res) => {
  const s = sessions.get(req.params.id);
  if (!s || s.status !== 'connected') return res.status(409).json({ error: 'session not connected' });
  try {
    const meta = await s.sock.groupFetchAllParticipating();
    const groups = Object.values(meta).map((g) => ({
      id: g.id, name: g.subject, size: g.participants?.length || 0,
    }));
    res.json({ ok: true, groups });
  } catch (e) {
    res.status(500).json({ error: e.message });
  }
});

// ---------- boot ----------

app.listen(PORT, () => console.log(`WA gateway listening on :${PORT}`));

// Re-open sessions that already have saved auth (survive restarts)
for (const dir of fs.existsSync(SESS_DIR) ? fs.readdirSync(SESS_DIR) : []) {
  const full = path.join(SESS_DIR, dir);
  if (fs.statSync(full).isDirectory() && fs.existsSync(path.join(full, 'creds.json'))) {
    startSession(dir).catch((e) => logger.warn(`restore ${dir}: ${e.message}`));
  }
}
