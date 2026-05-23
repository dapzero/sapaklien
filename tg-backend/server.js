const express = require('express');
const cors = require('cors');
const mysql = require('mysql2/promise');
const fs = require('fs');
const path = require('path');
const https = require('https');
const { TelegramClient } = require('telegram');
const { StringSession } = require('telegram/sessions');
const { NewMessage } = require('telegram/events');
require('dotenv').config({ path: '/var/www/wa-backend/.env' });

const { ChatGoogleGenerativeAI } = require("@langchain/google-genai");
const { GoogleGenerativeAIEmbeddings } = require("@langchain/google-genai");
const { MemoryVectorStore } = require("@langchain/classic/vectorstores/memory");
const { RecursiveCharacterTextSplitter } = require("@langchain/textsplitters");

const app = express();
app.use(cors({
    origin: process.env.ALLOWED_ORIGIN || 'https://sapaklien.my.id',
    methods: ['GET', 'POST'],
    allowedHeaders: ['Content-Type', 'X-Internal-Key'],
}));
app.use(express.json({ limit: '50mb' }));

const INTERNAL_API_KEY = process.env.INTERNAL_API_KEY;
app.use('/api', (req, res, next) => {
    if (!INTERNAL_API_KEY || req.headers['x-internal-key'] !== INTERNAL_API_KEY) {
        return res.status(401).json({ error: 'Unauthorized' });
    }
    next();
});

const dbPool = mysql.createPool({
    host: process.env.DB_HOST,
    user: process.env.DB_USER,
    password: process.env.DB_PASS,
    database: process.env.DB_NAME,
    waitForConnections: true,
    connectionLimit: 10,
    enableKeepAlive: true,
    keepAliveInitialDelay: 10000,
});

const uploadsDir = '/var/www/html/uploads';

// ===== AI BOT =====
const aiMemories = new Map();
const aiVectorStores = new Map();

async function loadMemory(chatId) {
    if (aiMemories.has(chatId)) return aiMemories.get(chatId);
    try {
        const [rows] = await dbPool.query("SELECT history, summary FROM ai_memories WHERE chat_id=?", [chatId]);
        const mem = rows.length > 0
            ? { history: JSON.parse(rows[0].history), summary: rows[0].summary }
            : { history: [], summary: "" };
        aiMemories.set(chatId, mem);
        return mem;
    } catch(e) {
        return { history: [], summary: "" };
    }
}

async function saveMemory(chatId, memory) {
    aiMemories.set(chatId, memory);
    try {
        await dbPool.query(
            "INSERT INTO ai_memories (chat_id, history, summary) VALUES (?,?,?) ON DUPLICATE KEY UPDATE history=VALUES(history), summary=VALUES(summary)",
            [chatId, JSON.stringify(memory.history), memory.summary]
        );
    } catch(e) {}
}

async function getAIReply(username, chatId, userMessage, settings) {
    if (!settings.api_keys) return null;
    const keyArray = String(settings.api_keys).split(',').map(k => k.trim()).filter(k => k);
    if (keyArray.length === 0) return null;

    const aiModel = settings.model || "gemini-1.5-flash";
    const systemMessage = settings.system_prompt || "Kamu adalah asisten AI.";
    const memKey = `tg_${username}_${chatId}`;

    for (const apiKey of keyArray) {
        try {
            let konteksRAG = "";
            if (settings.knowledge_base && String(settings.knowledge_base).trim()) {
                const kbText = String(settings.knowledge_base).trim();
                let cache = aiVectorStores.get(username);
                if (!cache || cache.text !== kbText) {
                    const splitter = new RecursiveCharacterTextSplitter({ chunkSize: 500, chunkOverlap: 50 });
                    const docs = await splitter.createDocuments([kbText]);
                    const embeddings = new GoogleGenerativeAIEmbeddings({ apiKey, model: "gemini-embedding-001" });
                    const vectorStore = await MemoryVectorStore.fromDocuments(docs, embeddings);
                    cache = { text: kbText, vectorStore };
                    aiVectorStores.set(username, cache);
                }
                const relevant = await cache.vectorStore.similaritySearch(userMessage, 3);
                konteksRAG = relevant.map((d, i) => `[Referensi ${i+1}]: ${d.pageContent}`).join('\n');
            }

            const model = new ChatGoogleGenerativeAI({ model: aiModel, apiKey, maxRetries: 1, timeout: 30000 });
            const memory = await loadMemory(memKey);
            memory.history.push({ role: 'user', content: userMessage });

            const prompt = `Instruksi: ${systemMessage}\n${konteksRAG ? `\nReferensi:\n${konteksRAG}\n` : ''}${memory.summary ? `\nRiwayat: ${memory.summary}\n` : ''}\nObrolan:\n${memory.history.map(m => `${m.role === 'user' ? 'Klien' : 'AI'}: ${m.content}`).join('\n')}\nAI:`;

            const response = await model.invoke(prompt);
            const reply = response.content.trim();

            memory.history.push({ role: 'ai', content: reply });
            if (memory.history.length > 20) memory.history.splice(0, 2);
            await saveMemory(memKey, memory);
            return reply;
        } catch(e) {
            continue;
        }
    }
    return null;
}
// ==================

// username -> { client, phone, displayName }
const activeSessions = new Map();
// username -> { resolve, reject, type } — pending OTP/2FA callbacks
const pendingAuth = new Map();

// ===== HELPERS =====

function downloadFile(url, dest) {
    return new Promise((resolve, reject) => {
        const file = fs.createWriteStream(dest);
        https.get(url, (res) => {
            res.pipe(file);
            file.on('finish', () => { file.close(); resolve(); });
        }).on('error', (err) => { fs.unlink(dest, () => {}); reject(err); });
    });
}

async function saveMessage(username, chatId, fromMe, text, type, filePath, tgMsgId) {
    try {
        await dbPool.query(
            "INSERT INTO tg_messages (username, chat_id, from_me, message_text, message_type, file_path, tg_message_id, is_read) VALUES (?,?,?,?,?,?,?,?)",
            [username, chatId, fromMe ? 1 : 0, text, type, filePath, tgMsgId, fromMe ? 1 : 0]
        );
    } catch(e) { console.error('[DB] saveMessage:', e.message); }
}

async function saveContact(username, chatId, contactName, tgUsername, isGroup) {
    try {
        await dbPool.query(
            "INSERT INTO tg_contacts (username, chat_id, contact_name, tg_username, is_group) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE contact_name=VALUES(contact_name), tg_username=VALUES(tg_username)",
            [username, chatId, contactName, tgUsername || '', isGroup ? 1 : 0]
        );
    } catch(e) {}
}

// ===== SESSION MANAGEMENT =====

async function startUserSession(username, apiId, apiHash, sessionString) {
    // Stop existing
    if (activeSessions.has(username)) {
        try { await activeSessions.get(username).client.disconnect(); } catch(e) {}
        activeSessions.delete(username);
    }

    const session = new StringSession(sessionString || '');
    const client = new TelegramClient(session, parseInt(apiId), apiHash, {
        connectionRetries: 5,
        useWSS: false,
    });

    await client.connect();

    // Listen for incoming messages
    client.addEventHandler(async (event) => {
        const msg = event.message;
        if (!msg) return;

        const chatId = String(msg.chatId || msg.peerId?.userId || msg.peerId?.channelId || msg.peerId?.chatId || '');
        if (!chatId) return;

        const text = msg.message || '';
        const fromMe = msg.out || false;
        const type = msg.media ? (msg.photo ? 'photo' : 'document') : 'text';

        // Save contact info
        try {
            const entity = await client.getEntity(msg.peerId);
            const contactName = entity.title || [entity.firstName, entity.lastName].filter(Boolean).join(' ') || entity.username || chatId;
            const tgUsername = entity.username || '';
            const isGroup = !!(entity.title && (entity.megagroup !== undefined || entity.broadcast !== undefined));
            await saveContact(username, chatId, contactName, tgUsername, isGroup);
        } catch(e) {}

        await saveMessage(username, chatId, fromMe, text, type, null, msg.id);

        // AI auto-reply for incoming text messages (non-group)
        if (!fromMe && text) {
            try {
                const [botSettings] = await dbPool.query("SELECT * FROM wa_bot_settings WHERE username=? AND is_active=1", [username]);
                if (botSettings.length > 0) {
                    const settings = botSettings[0];
                    // Cek keyword sebelum AI
                    const lowerText = text.toLowerCase();
                    const [ikRows] = await dbPool.query("SELECT keyword FROM ignored_keywords WHERE username=?", [username]);
                    if (ikRows.find(r => lowerText.includes(r.keyword.toLowerCase()))) return;
                    const [kwRows] = await dbPool.query("SELECT keyword, reply FROM keyword_replies WHERE username=?", [username]);
                    const kwMatch = kwRows.find(r => lowerText.includes(r.keyword.toLowerCase()));
                    if (kwMatch) {
                        await client.sendMessage(msg.peerId, { message: kwMatch.reply });
                        await saveMessage(username, chatId, true, kwMatch.reply, 'text', null, null);
                    } else {
                        const aiReply = await getAIReply(username, chatId, text, settings);
                        if (aiReply) {
                            await client.sendMessage(msg.peerId, { message: aiReply });
                            await saveMessage(username, chatId, true, aiReply, 'text', null, null);
                        }
                    }
                }
            } catch(e) { console.error('[TG AI]', e.message); }
        }
    }, new NewMessage({ incoming: true }));

    const me = await client.getMe();
    const displayName = [me.firstName, me.lastName].filter(Boolean).join(' ') || me.username || String(me.id);
    const newSessionString = session.save();

    activeSessions.set(username, { client, displayName, phone: me.phone });

    // Persist session to DB
    await dbPool.query(
        "INSERT INTO tg_user_sessions (username, api_id, api_hash, session_string, phone, display_name, is_connected) VALUES (?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE session_string=VALUES(session_string), phone=VALUES(phone), display_name=VALUES(display_name), is_connected=1",
        [username, apiId, apiHash, newSessionString, me.phone || '', displayName]
    );

    return { displayName, phone: me.phone };
}

async function restoreSessions() {
    try {
        const [rows] = await dbPool.query("SELECT username, api_id, api_hash, session_string FROM tg_user_sessions WHERE is_connected=1 AND session_string != ''");
        for (const row of rows) {
            try {
                await startUserSession(row.username, row.api_id, row.api_hash, row.session_string);
                console.log(`[TG] Restored session: ${row.username}`);
            } catch(e) {
                console.error(`[TG] Failed restore ${row.username}:`, e.message);
                await dbPool.query("UPDATE tg_user_sessions SET is_connected=0 WHERE username=?", [row.username]);
            }
        }
    } catch(e) { console.error('[TG] restoreSessions:', e.message); }
}

// ===== AUTH FLOW =====

// Step 1: Request OTP
app.post('/api/connect', async (req, res) => {
    const { userId, apiId, apiHash, phone } = req.body;
    if (!userId || !apiId || !apiHash || !phone) {
        return res.json({ success: false, message: 'userId, apiId, apiHash, phone diperlukan' });
    }

    try {
        // Stop existing
        if (activeSessions.has(userId)) {
            try { await activeSessions.get(userId).client.disconnect(); } catch(e) {}
            activeSessions.delete(userId);
        }
        pendingAuth.delete(userId);

        const session = new StringSession('');
        const client = new TelegramClient(session, parseInt(apiId), apiHash, { connectionRetries: 5, requestRetries: 3 });
        await client.connect();

        // Store client temporarily for OTP step
        activeSessions.set(userId, { client, _pending: true, apiId, apiHash, phone });

        // Send OTP
        const result = await client.sendCode({ apiId: parseInt(apiId), apiHash }, phone);

        // Store phoneCodeHash for verification
        activeSessions.get(userId)._phoneCodeHash = result.phoneCodeHash;

        res.json({ success: true, status: 'otp_sent', message: 'Kode OTP dikirim ke Telegram Anda' });
    } catch(e) {
        res.json({ success: false, message: e.message });
    }
});

// Step 2: Submit OTP
app.post('/api/submit-otp', async (req, res) => {
    const { userId, code } = req.body;
    if (!userId || !code) return res.json({ success: false, message: 'userId dan code diperlukan' });

    const sessionData = activeSessions.get(userId);
    if (!sessionData || !sessionData._pending) {
        return res.json({ success: false, message: 'Tidak ada sesi OTP aktif. Mulai ulang dengan /api/connect' });
    }

    const { client, apiId, apiHash, phone, _phoneCodeHash } = sessionData;

    try {
        await client.invoke(new (require('telegram/tl').Api.auth.SignIn)({
            phoneNumber: phone,
            phoneCodeHash: _phoneCodeHash,
            phoneCode: String(code).trim(),
        }));

        const me = await client.getMe();
        const displayName = [me.firstName, me.lastName].filter(Boolean).join(' ') || me.username || String(me.id);
        const newSessionString = client.session.save();

        // Register message handler
        client.addEventHandler(async (event) => {
            const msg = event.message;
            if (!msg) return;
            const chatId = String(msg.chatId || '');
            if (!chatId) return;
            const text = msg.message || '';
            const fromMe = msg.out || false;
            const type = msg.media ? 'document' : 'text';
            try {
                const entity = await client.getEntity(msg.peerId);
                const contactName = entity.title || [entity.firstName, entity.lastName].filter(Boolean).join(' ') || entity.username || chatId;
                await saveContact(userId, chatId, contactName, entity.username || '', !!(entity.title));
            } catch(e) {}
            await saveMessage(userId, chatId, fromMe, text, type, null, msg.id);
            if (!fromMe && text) {
                try {
                    const [botSettings] = await dbPool.query("SELECT * FROM wa_bot_settings WHERE username=? AND is_active=1", [userId]);
                    if (botSettings.length > 0) {
                        const lowerTextU = text.toLowerCase();
                        const [ikRowsU] = await dbPool.query("SELECT keyword FROM ignored_keywords WHERE username=?", [userId]);
                        if (ikRowsU.find(r => lowerTextU.includes(r.keyword.toLowerCase()))) return;
                        const [kwRows] = await dbPool.query("SELECT keyword, reply FROM keyword_replies WHERE username=?", [userId]);
                        const kwMatch = kwRows.find(r => lowerTextU.includes(r.keyword.toLowerCase()));
                        if (kwMatch) {
                            await client.sendMessage(msg.peerId, { message: kwMatch.reply });
                            await saveMessage(userId, chatId, true, kwMatch.reply, 'text', null, null);
                        } else {
                            const aiReply = await getAIReply(userId, chatId, text, botSettings[0]);
                            if (aiReply) {
                                await client.sendMessage(msg.peerId, { message: aiReply });
                                await saveMessage(userId, chatId, true, aiReply, 'text', null, null);
                            }
                        }
                    }
                } catch(e) {}
            }
        }, new NewMessage({ incoming: true }));

        activeSessions.set(userId, { client, displayName, phone: me.phone });

        await dbPool.query(
            "INSERT INTO tg_user_sessions (username, api_id, api_hash, session_string, phone, display_name, is_connected) VALUES (?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE session_string=VALUES(session_string), phone=VALUES(phone), display_name=VALUES(display_name), is_connected=1",
            [userId, apiId, apiHash, newSessionString, me.phone || '', displayName]
        );

        res.json({ success: true, status: 'connected', displayName, phone: me.phone });
    } catch(e) {
        if (e.message && e.message.includes('SESSION_PASSWORD_NEEDED')) {
            // 2FA required
            activeSessions.get(userId)._need2fa = true;
            return res.json({ success: false, status: 'need_2fa', message: 'Akun ini menggunakan 2FA. Kirim password via /api/submit-2fa' });
        }
        res.json({ success: false, message: e.message });
    }
});

// Step 3 (optional): Submit 2FA password
app.post('/api/submit-2fa', async (req, res) => {
    const { userId, password } = req.body;
    if (!userId || !password) return res.json({ success: false, message: 'userId dan password diperlukan' });

    const sessionData = activeSessions.get(userId);
    if (!sessionData || !sessionData._pending) {
        return res.json({ success: false, message: 'Tidak ada sesi aktif' });
    }

    const { client, apiId, apiHash } = sessionData;

    try {
        await client.signInWithPassword({ apiId: parseInt(apiId), apiHash }, {
            password: async () => password,
            onError: (err) => { throw err; }
        });

        const me = await client.getMe();
        const displayName = [me.firstName, me.lastName].filter(Boolean).join(' ') || me.username || String(me.id);
        const newSessionString = client.session.save();

        client.addEventHandler(async (event) => {
            const msg = event.message;
            if (!msg) return;
            const chatId = String(msg.chatId || '');
            if (!chatId) return;
            const text = msg.message || '';
            const fromMe = msg.out || false;
            try {
                const entity = await client.getEntity(msg.peerId);
                const contactName = entity.title || [entity.firstName, entity.lastName].filter(Boolean).join(' ') || entity.username || chatId;
                await saveContact(userId, chatId, contactName, entity.username || '', !!(entity.title));
            } catch(e) {}
            await saveMessage(userId, chatId, fromMe, text, 'text', null, msg.id);
            if (!fromMe && text) {
                try {
                    const [botSettings] = await dbPool.query("SELECT * FROM wa_bot_settings WHERE username=? AND is_active=1", [userId]);
                    if (botSettings.length > 0) {
                        const lowerTextU = text.toLowerCase();
                        const [ikRowsU] = await dbPool.query("SELECT keyword FROM ignored_keywords WHERE username=?", [userId]);
                        if (ikRowsU.find(r => lowerTextU.includes(r.keyword.toLowerCase()))) return;
                        const [kwRows] = await dbPool.query("SELECT keyword, reply FROM keyword_replies WHERE username=?", [userId]);
                        const kwMatch = kwRows.find(r => lowerTextU.includes(r.keyword.toLowerCase()));
                        if (kwMatch) {
                            await client.sendMessage(msg.peerId, { message: kwMatch.reply });
                            await saveMessage(userId, chatId, true, kwMatch.reply, 'text', null, null);
                        } else {
                            const aiReply = await getAIReply(userId, chatId, text, botSettings[0]);
                            if (aiReply) {
                                await client.sendMessage(msg.peerId, { message: aiReply });
                                await saveMessage(userId, chatId, true, aiReply, 'text', null, null);
                            }
                        }
                    }
                } catch(e) {}
            }
        }, new NewMessage({ incoming: true }));

        activeSessions.set(userId, { client, displayName, phone: me.phone });

        await dbPool.query(
            "INSERT INTO tg_user_sessions (username, api_id, api_hash, session_string, phone, display_name, is_connected) VALUES (?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE session_string=VALUES(session_string), phone=VALUES(phone), display_name=VALUES(display_name), is_connected=1",
            [userId, apiId, apiHash, newSessionString, me.phone || '', displayName]
        );

        res.json({ success: true, status: 'connected', displayName, phone: me.phone });
    } catch(e) {
        res.json({ success: false, message: e.message });
    }
});

// Check status
app.get('/api/check-status', async (req, res) => {
    const { userId } = req.query;
    if (!userId) return res.json({ connected: false });

    const s = activeSessions.get(userId);
    if (s && !s._pending) {
        return res.json({ connected: true, displayName: s.displayName, phone: s.phone });
    }

    try {
        const [rows] = await dbPool.query("SELECT display_name, phone FROM tg_user_sessions WHERE username=? AND is_connected=1", [userId]);
        if (rows.length > 0) return res.json({ connected: false, displayName: rows[0].display_name, phone: rows[0].phone });
    } catch(e) {}

    res.json({ connected: false });
});

// Disconnect
app.post('/api/disconnect', async (req, res) => {
    const { userId } = req.body;
    if (!userId) return res.json({ success: false });

    if (activeSessions.has(userId)) {
        try { await activeSessions.get(userId).client.disconnect(); } catch(e) {}
        activeSessions.delete(userId);
    }

    try { await dbPool.query("UPDATE tg_user_sessions SET is_connected=0 WHERE username=?", [userId]); } catch(e) {}
    res.json({ success: true });
});

// Send message
app.post('/api/send-message', async (req, res) => {
    const { userId, chatId, text, image } = req.body;
    if (!userId || !chatId) return res.json({ success: false, message: 'userId dan chatId diperlukan' });

    const s = activeSessions.get(userId);
    if (!s || s._pending) return res.json({ success: false, message: 'Akun tidak terhubung' });

    // Resolve peer: prefer username from DB, fallback to BigInt
    let peer;
    try {
        const [rows] = await dbPool.query("SELECT tg_username FROM tg_contacts WHERE username=? AND chat_id=?", [userId, chatId]);
        const username = rows[0]?.tg_username;
        peer = username ? username : BigInt(chatId);
    } catch(e) {
        peer = BigInt(chatId);
    }

    try {
        let sentMsg;
        let messageText = text || '';
        let filePath = null;
        let msgType = 'text';

        if (image) {
            const base64Data = image.replace(/^data:image\/\w+;base64,/, '');
            const buffer = Buffer.from(base64Data, 'base64');
            const fileName = `tg_${Date.now()}.jpg`;
            const destPath = path.join(uploadsDir, fileName);
            fs.writeFileSync(destPath, buffer);
            filePath = `/uploads/${fileName}`;
            sentMsg = await s.client.sendFile(peer, { file: destPath, caption: text || '' });
            messageText = `[IMAGE:${filePath}] ${text || ''}`;
            msgType = 'photo';
        } else {
            sentMsg = await s.client.sendMessage(peer, { message: text });
        }

        await saveMessage(userId, chatId, true, messageText, msgType, filePath, sentMsg.id);
        res.json({ success: true });
    } catch(e) {
        res.json({ success: false, message: e.message });
    }
});

// Get chats
app.get('/api/chats', async (req, res) => {
    const { userId } = req.query;
    if (!userId) return res.json({ success: false, chats: [] });

    try {
        const [chats] = await dbPool.query(
            `SELECT c.chat_id, c.contact_name, c.tg_username, c.is_group,
                (SELECT message_text FROM tg_messages WHERE username=? AND chat_id=c.chat_id ORDER BY timestamp DESC LIMIT 1) as last_msg,
                (SELECT from_me FROM tg_messages WHERE username=? AND chat_id=c.chat_id ORDER BY timestamp DESC LIMIT 1) as last_from_me,
                (SELECT timestamp FROM tg_messages WHERE username=? AND chat_id=c.chat_id ORDER BY timestamp DESC LIMIT 1) as last_time,
                (SELECT COUNT(*) FROM tg_messages WHERE username=? AND chat_id=c.chat_id AND from_me=0 AND is_read=0) as unread
             FROM tg_contacts c WHERE c.username=? AND c.is_group=0 ORDER BY last_time DESC`,
            [userId, userId, userId, userId, userId]
        );
        res.json({ success: true, chats });
    } catch(e) {
        res.json({ success: false, chats: [], error: e.message });
    }
});

// Get messages
app.get('/api/messages', async (req, res) => {
    const { userId, chatId } = req.query;
    if (!userId || !chatId) return res.json({ success: false, messages: [] });

    try {
        await dbPool.query("UPDATE tg_messages SET is_read=1 WHERE username=? AND chat_id=? AND from_me=0", [userId, chatId]);
        const [messages] = await dbPool.query("SELECT * FROM tg_messages WHERE username=? AND chat_id=? ORDER BY timestamp ASC", [userId, chatId]);
        const [contact] = await dbPool.query("SELECT contact_name, tg_username, is_group FROM tg_contacts WHERE username=? AND chat_id=?", [userId, chatId]);
        res.json({ success: true, messages, contact: contact[0] || null });
    } catch(e) {
        res.json({ success: false, messages: [], error: e.message });
    }
});

// Poll
app.get('/api/poll', async (req, res) => {
    const { userId, chatId, since } = req.query;
    if (!userId) return res.json({ success: false });

    try {
        let messages, params;
        if (chatId) {
            [messages] = await dbPool.query("SELECT * FROM tg_messages WHERE username=? AND chat_id=? AND timestamp > ? ORDER BY timestamp ASC", [userId, chatId, since || '2000-01-01']);
        } else {
            [messages] = await dbPool.query("SELECT * FROM tg_messages WHERE username=? AND timestamp > ? ORDER BY timestamp ASC", [userId, since || '2000-01-01']);
        }
        const [unreadRows] = await dbPool.query("SELECT chat_id, COUNT(*) as cnt FROM tg_messages WHERE username=? AND from_me=0 AND is_read=0 GROUP BY chat_id", [userId]);
        const unread = {};
        unreadRows.forEach(r => { unread[r.chat_id] = r.cnt; });
        res.json({ success: true, messages, unread });
    } catch(e) {
        res.json({ success: false, messages: [], unread: {} });
    }
});

// Stats
app.get('/api/stats', async (req, res) => {
    const { userId } = req.query;
    if (!userId) return res.json({ success: false });
    try {
        const [[{ total_in }]] = await dbPool.query("SELECT COUNT(*) as total_in FROM tg_messages WHERE username=? AND from_me=0", [userId]);
        const [[{ total_out }]] = await dbPool.query("SELECT COUNT(*) as total_out FROM tg_messages WHERE username=? AND from_me=1", [userId]);
        const [[{ total_contacts }]] = await dbPool.query("SELECT COUNT(*) as total_contacts FROM tg_contacts WHERE username=?", [userId]);
        res.json({ success: true, total_in, total_out, total_contacts });
    } catch(e) { res.json({ success: false }); }
});

const PORT = process.env.TG_PORT || 3001;
app.listen(PORT, '0.0.0.0', async () => {
    console.log(`[TG Backend] Running on port ${PORT}`);
    await restoreSessions();
});
