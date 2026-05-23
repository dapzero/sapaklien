require('dotenv').config();
const express = require('express');
const cors = require('cors');
const rateLimit = require('express-rate-limit');
const webpush = require('web-push');
// --- PERUBAHAN: Menambahkan fetchLatestBaileysVersion untuk mengambil versi WA terbaru ---
const { default: makeWASocket, useMultiFileAuthState, DisconnectReason, downloadMediaMessage, jidNormalizedUser, fetchLatestBaileysVersion } = require('@whiskeysockets/baileys');
const pino = require('pino');
const fs = require('fs');
const path = require('path');
const mysql = require('mysql2/promise');

const { ChatGoogleGenerativeAI, GoogleGenerativeAIEmbeddings } = require("@langchain/google-genai");
const { PromptTemplate } = require("@langchain/core/prompts");
const { MemoryVectorStore } = require("@langchain/classic/vectorstores/memory");
const { RecursiveCharacterTextSplitter } = require("@langchain/textsplitters");

const aiMemories = new Map(); 
// --- MESIN BYTE ROVER (PEMBUAT KESIMPULAN) ---
async function updateRollingSummary(chatId, modelInstance) {
    const memory = await loadMemory(chatId);
    
    if (!memory || memory.history.length <= 6) return;

    const messagesToSummarize = memory.history.splice(0, 2);

    const summaryPrompt = `
    Tugas Anda adalah memperbarui ringkasan percakapan.
    
    Ringkasan Sebelumnya:
    "${memory.summary || 'Belum ada ringkasan.'}"
    
    Pesan Baru yang Harus Digabungkan ke Ringkasan:
    ${messagesToSummarize.map(m => `${m.role === 'user' ? 'Klien' : 'AI'}: ${m.content}`).join('\n')}
    
    Buatlah ringkasan singkat dalam 1 paragraf tentang siapa klien ini dan apa yang sedang dibahas. Jangan beri teks pembuka.
    `;

    try {
        const response = await modelInstance.invoke(summaryPrompt);
        memory.summary = response.content.trim();
        await saveMemory(chatId, memory);
    } catch (error) {
        console.error("Gagal merangkum:", error);
        memory.history.unshift(...messagesToSummarize);
        await saveMemory(chatId, memory);
    }
}
// ---------------------------------------------

const aiVectorStores = new Map(); 

const app = express();
app.use(cors({
    origin: process.env.ALLOWED_ORIGIN || 'https://sapaklien.my.id',
    methods: ['GET', 'POST'],
    allowedHeaders: ['Content-Type', 'X-Internal-Key'],
}));
app.use(express.json({ limit: '50mb' }));

// Auth middleware — semua /api/* wajib kirim header X-Internal-Key
const INTERNAL_API_KEY = process.env.INTERNAL_API_KEY;
app.use('/api', (req, res, next) => {
    if (!INTERNAL_API_KEY || req.headers['x-internal-key'] !== INTERNAL_API_KEY) {
        return res.status(401).json({ error: 'Unauthorized' });
    }
    next();
});

// Rate limiting — max 60 request/menit per IP
const apiLimiter = rateLimit({
    windowMs: 60 * 1000,
    max: 60,
    standardHeaders: true,
    legacyHeaders: false,
    message: { error: 'Terlalu banyak request, coba lagi sebentar.' }
});
// Endpoint berat dibatasi lebih ketat: 10 req/menit
const heavyLimiter = rateLimit({
    windowMs: 60 * 1000,
    max: 10,
    standardHeaders: true,
    legacyHeaders: false,
    message: { error: 'Terlalu banyak request, coba lagi sebentar.' }
});
app.use('/api', apiLimiter);
app.use('/api/get-pairing-code', heavyLimiter);
app.use('/api/send-message', heavyLimiter);
app.use('/api/start-randomizer', heavyLimiter);

const MAX_SESSIONS = parseInt(process.env.MAX_SESSIONS) || 50;
const dbConfig = {
    host: process.env.DB_HOST,
    user: process.env.DB_USER,
    password: process.env.DB_PASS,
    database: process.env.DB_NAME,
    waitForConnections: true,
    connectionLimit: 10,
    enableKeepAlive: true,
    keepAliveInitialDelay: 10000,
};


const dbPool = mysql.createPool(dbConfig);

// Setup Web Push VAPID
try {
    webpush.setVapidDetails(
        process.env.VAPID_EMAIL,
        process.env.VAPID_PUBLIC_KEY,
        process.env.VAPID_PRIVATE_KEY
    );
} catch(e) { console.warn('⚠️ Web Push VAPID tidak dikonfigurasi:', e.message); }

// Buat tabel push_subscriptions jika belum ada
dbPool.query(`CREATE TABLE IF NOT EXISTS push_subscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(255) NOT NULL,
    subscription JSON NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_user_endpoint (username, (CAST(subscription->>'$.endpoint' AS CHAR(500))))
)`).catch(() => {
    // Fallback jika DB tidak support JSON key index
    dbPool.query(`CREATE TABLE IF NOT EXISTS push_subscriptions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        endpoint TEXT NOT NULL,
        subscription JSON NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )`).catch(e => console.error("Gagal buat tabel push_subscriptions:", e));
});

// Buat tabel ai_memories jika belum ada
dbPool.query(`CREATE TABLE IF NOT EXISTS ai_memories (
    chat_id VARCHAR(255) PRIMARY KEY,
    history JSON NOT NULL DEFAULT ('[]'),
    summary TEXT NOT NULL DEFAULT '',
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)`).catch(e => console.error("Gagal buat tabel ai_memories:", e));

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
    } catch(e) { console.error("Gagal simpan memory:", e); }
}

const crypto = require('crypto');
const sessions = new Map();
const creatingSession = new Set(); // guard: cegah dua createSession bersamaan untuk userId yang sama
const reconnectAttempts = new Map(); // track jumlah retry per userId untuk exponential backoff
const sessionsDir = path.join(__dirname, 'sessions');
function hashUserId(userId) {
    return crypto.createHash('sha256').update(userId).digest('hex').slice(0, 16);
}
const uploadsDir = '/var/www/html/uploads'; 
const randomizerTasks = new Map();

const botLogsStore = new Map();
function pushBotLog(userId, type, message) {
    if (!botLogsStore.has(userId)) botLogsStore.set(userId, []);
    const logs = botLogsStore.get(userId);
    const timeStr = new Date().toLocaleTimeString('id-ID', { hour12: false });
    logs.push({ time: timeStr, type: type, text: message });
    if (logs.length > 50) logs.shift();
}

if (!fs.existsSync(sessionsDir)) fs.mkdirSync(sessionsDir, { recursive: true });
if (!fs.existsSync(uploadsDir)) fs.mkdirSync(uploadsDir, { recursive: true });

function getRandomDelay(delayStr, defaultMinMs, defaultMaxMs) {
    try {
        if (!delayStr || !delayStr.includes('-')) { let val = parseInt(delayStr) * 1000; return isNaN(val) ? defaultMinMs : val; }
        const parts = delayStr.split('-'); let min = parseInt(parts[0].trim()) * 1000; let max = parseInt(parts[1].trim()) * 1000;
        if (isNaN(min) || isNaN(max)) return Math.floor(Math.random() * (defaultMaxMs - defaultMinMs + 1)) + defaultMinMs;
        if (min > max) { let temp = min; min = max; max = temp; }
        return Math.floor(Math.random() * (max - min + 1)) + min;
    } catch(e) { return Math.floor(Math.random() * (defaultMaxMs - defaultMinMs + 1)) + defaultMinMs; }
}

async function getLinkPreview(text) {
    const urlRegex = /(https?:\/\/[^\s]+)/; const match = text.match(urlRegex); if (!match) return null; const url = match[0];
    try {
        const controller = new AbortController(); const timeoutId = setTimeout(() => controller.abort(), 5000);
        const response = await fetch(url, { headers: { 'User-Agent': 'WhatsApp/2.23.16.76 A', 'Accept': 'text/html' }, redirect: 'follow', signal: controller.signal });
        clearTimeout(timeoutId); const html = await response.text();
        function extractMeta(prop) {
            const r1 = new RegExp(`<meta[^>]+property="${prop}"[^>]+content="([^"]+)"`, 'i'); const r2 = new RegExp(`<meta[^>]+content="([^"]+)"[^>]+property="${prop}"`, 'i');
            return html.match(r1)?.[1] || html.match(r2)?.[1] || "";
        }
        let title = extractMeta('og:title') || html.match(/<title>([^<]+)<\/title>/i)?.[1] || "Tautan";
        let desc = extractMeta('og:description') || ""; let image = extractMeta('og:image'); if (!image) return null;
        if (image.startsWith('/')) { const urlObj = new URL(url); image = urlObj.origin + image; }
        const imgController = new AbortController(); const imgTimeout = setTimeout(() => imgController.abort(), 5000);
        const imgRes = await fetch(image, { signal: imgController.signal }); clearTimeout(imgTimeout);
        const arrayBuf = await imgRes.arrayBuffer(); const buffer = Buffer.from(arrayBuf);
        const cleanText = (str) => str.replace(/&#x27;/g, "'").replace(/&quot;/g, '"').replace(/&amp;/g, '&').substring(0, 100);
        return { title: cleanText(title), body: cleanText(desc), thumbnail: buffer, sourceUrl: url, mediaType: 1, renderLargerThumbnail: true };
    } catch (err) { return null; }
}

// --- FUNGSI UTAMA AI (TERMASUK RAG & BYTE ROVER) ---
async function getAIReply(userId, remoteJid, userMessage, settings) {
    if (!settings.api_keys) {
        pushBotLog(userId, 'error', "⚠️ API Key belum diisi di pengaturan!");
        console.log("⚠️ API Key belum diisi di database!");
        return null;
    }

    const keyArray = String(settings.api_keys).split(',').map(k => k.trim()).filter(k => k !== '');
    if (keyArray.length === 0) {
        pushBotLog(userId, 'error', "⚠️ Format API Key kosong atau salah!");
        return null;
    }

    const aiModel = settings.model && String(settings.model).trim() !== '' ? settings.model : "gemini-1.5-flash";
    let systemMessage = settings.system_prompt || "Kamu adalah asisten AI dari Sapaklien.";
    const chatId = `${userId}_${remoteJid}`; 

    // Lapor bahwa AI mulai memproses pesan
    pushBotLog(userId, 'info', `🧠 Memproses chat dari nomor ${remoteJid.split('@')[0]}...`);

    for (let apiKey of keyArray) {
        const shortKey = apiKey.substring(0, 8) + "..."; // Singkat key untuk keamanan log
        try {
            // 1. BACA DOKUMEN (Fitur RAG)
            let konteksRAG = "Tidak ada dokumen referensi tambahan.";
            if (settings.knowledge_base && String(settings.knowledge_base).trim() !== '') {
                const kbText = String(settings.knowledge_base).trim();
                let cache = aiVectorStores.get(userId);
                
                if (!cache || cache.text !== kbText) {
                    const pemotongTeks = new RecursiveCharacterTextSplitter({ chunkSize: 500, chunkOverlap: 50 });
                    const hasilPotongan = await pemotongTeks.createDocuments([kbText]);
                    const embeddings = new GoogleGenerativeAIEmbeddings({ apiKey: apiKey, model: "gemini-embedding-001" });
                    const vectorStore = await MemoryVectorStore.fromDocuments(hasilPotongan, embeddings);
                    cache = { text: kbText, vectorStore: vectorStore };
                    aiVectorStores.set(userId, cache);
                }
                
                const dokumenRelevan = await cache.vectorStore.similaritySearch(userMessage, 3);
                konteksRAG = "";
                dokumenRelevan.forEach((doc, index) => { konteksRAG += `[Referensi ${index + 1}]: ${doc.pageContent}\n`; });
            }

            // 2. SIAPKAN MODEL GEMINI
            const chatModel = new ChatGoogleGenerativeAI({ model: aiModel, apiKey: apiKey });

            // 3. AMBIL MEMORI BYTE ROVER
            const currentMemory = await loadMemory(chatId);
            currentMemory.history.push({ role: 'user', content: userMessage });

            // 4. GABUNGKAN SEMUA KONTEKS
            const contextPrompt = `Instruksi Sistem Utama: ${systemMessage}\n\nReferensi Dokumen Pengetahuan:\n${konteksRAG}\n\nINGATAN TENTANG KLIEN INI:\n${currentMemory.summary || "Ini klien baru, belum ada riwayat."}\n\nOBROLAN TERBARU:\n${currentMemory.history.map(m => `${m.role === 'user' ? 'Klien' : 'AI'}: ${m.content}`).join('\n')}\nAI:`;

            // 5. MINTA JAWABAN GEMINI
            const aiResponse = await chatModel.invoke(contextPrompt);
            const replyText = aiResponse.content.trim();

            // 6. SIMPAN JAWABAN DAN JALANKAN PERANGKUM DI LATAR BELAKANG
            currentMemory.history.push({ role: 'ai', content: replyText });
            await saveMemory(chatId, currentMemory);
            updateRollingSummary(chatId, chatModel).catch(err => console.error("Error Summary:", err));

            // Lapor bahwa balasan sukses dibuat
            pushBotLog(userId, 'success', `✅ Berhasil membalas menggunakan API Key (${shortKey})`);
            return replyText; 

        } catch (error) { 
            console.error("Error API:", error);
            // Lapor jika API kena limit atau bermasalah
            pushBotLog(userId, 'error', `🔄 API Key (${shortKey}) Terkena Limit/Error. Beralih ke Key selanjutnya...`);
            continue; 
        }
    }
    
    // Lapor jika semua API Key di dalam database sudah habis/limit
    pushBotLog(userId, 'error', `❌ Semua API Key habis/limit! Mencoba key dari pool...`);

    // Fallback: coba key dari pool yang belum di-assign
    try {
        const [poolKeys] = await dbPool.query("SELECT api_key FROM apikey_pool WHERE assigned_to IS NULL LIMIT 5");
        for (const row of poolKeys) {
            const apiKey = row.api_key;
            const shortKey = apiKey.substring(0, 8) + "...";
            try {
                const chatModel = new ChatGoogleGenerativeAI({ model: settings.model || "gemini-1.5-flash", apiKey });
                const currentMemory = await loadMemory(`${userId}_${remoteJid}`);
                currentMemory.history.push({ role: 'user', content: userMessage });
                const contextPrompt = `${settings.system_prompt || "Kamu adalah asisten AI."}\n\nOBROLAN TERBARU:\n${currentMemory.history.map(m => `${m.role === 'user' ? 'Klien' : 'AI'}: ${m.content}`).join('\n')}\nAI:`;
                const aiResponse = await chatModel.invoke(contextPrompt);
                const replyText = aiResponse.content.trim();
                currentMemory.history.push({ role: 'ai', content: replyText });
                await saveMemory(`${userId}_${remoteJid}`, currentMemory);
                pushBotLog(userId, 'success', `✅ Berhasil via pool key (${shortKey})`);
                return replyText;
            } catch (e) {
                pushBotLog(userId, 'error', `🔄 Pool key (${shortKey}) juga limit/error.`);
            }
        }
    } catch(e) {}

    pushBotLog(userId, 'error', `❌ Semua key (termasuk pool) habis/limit! Bot gagal membalas.`);
    return null;
}
// ----------------------------------------------------


async function createSession(userId) {
    try {
        if (!userId) return;
        if (creatingSession.has(userId)) return; // sudah ada proses pembuatan session untuk userId ini
        creatingSession.add(userId);
        const sessionDir = path.join(sessionsDir, hashUserId(userId)); 
        if (!fs.existsSync(sessionDir)) fs.mkdirSync(sessionDir, { recursive: true });
        const { state, saveCreds: _saveCreds } = await useMultiFileAuthState(sessionDir);
        const saveCreds = async () => {
            if (!fs.existsSync(sessionDir)) return;
            try { await _saveCreds(); } catch(e) { /* folder mungkin sudah dihapus saat disconnect */ }
        };
        
        // Simpan userId asli agar bisa di-load ulang saat restart
        const userIdFile = path.join(sessionDir, '_userid.txt');
        if (!fs.existsSync(userIdFile)) {
            try { fs.writeFileSync(userIdFile, userId, 'utf8'); } catch(e) {}
        }
        
        // --- FIX LOOP BUG: Ambil versi WA Web resmi terbaru ---
        const { version } = await fetchLatestBaileysVersion();
        
        const sock = makeWASocket({ 
            version: version,
            auth: state, 
            printQRInTerminal: false, 
            logger: pino({ level: 'silent' }), 
            browser: ['Windows', 'Chrome', '122.0.0.0'], 
            markOnlineOnConnect: false,
            keepAliveIntervalMs: 25_000,
            connectTimeoutMs: 60_000,
            defaultQueryTimeoutMs: 60_000,
            retryRequestDelayMs: 2000,
        });
        
        sock.ev.on('creds.update', saveCreds);
        
        if (!sessions.has(userId)) { 
            sessions.set(userId, { sock: sock, isConnected: false, lidMap: new Map(), jidToLidMap: new Map() }); 
        } else {
            // Tutup socket lama sebelum diganti agar tidak ada dua koneksi aktif (penyebab conflict 440)
            const oldSock = sessions.get(userId).sock;
            if (oldSock && oldSock !== sock) {
                try { oldSock.ev.removeAllListeners(); oldSock.ws?.close(); } catch(e) {}
            }
            sessions.get(userId).sock = sock; 
            sessions.get(userId).isConnected = false;
            if (!sessions.get(userId).jidToLidMap) sessions.get(userId).jidToLidMap = new Map(); 
        }
        
        const sessionData = sessions.get(userId);

sock.ev.on('connection.update', (update) => {
    console.log("🔄 [STATUS WA]:", update.connection || "Proses...");
            const { connection, lastDisconnect } = update;
            if (connection === 'close') {
                const reason = lastDisconnect?.error?.output?.statusCode;
                console.log(`🔌 [DISCONNECT] userId=${userId} reason=${reason} error=${lastDisconnect?.error?.message}`);
                if (sessions.has(userId)) sessions.get(userId).isConnected = false;
                
                // Logout / banned / unauthorized → hapus sesi permanen
                if (reason === DisconnectReason.loggedOut || reason === 401 || reason === 403) {
                    const wasRegistered = sock.authState.creds.registered;
                    (async () => {
                        try {
                            // Hanya hapus api_keys jika sesi sudah pernah terdaftar (bukan gagal pairing)
                            if (wasRegistered) {
                                await dbPool.query("UPDATE apikey_pool SET assigned_to=NULL WHERE assigned_to=?", [userId]);
                                await dbPool.query("UPDATE wa_bot_settings SET api_keys='' WHERE username=?", [userId]);
                            }
                        } catch(e) {}
                        try {
                            if (fs.existsSync(sessionDir)) fs.rmSync(sessionDir, { recursive: true, force: true });
                            sessions.delete(userId);
                        } catch(e) {}
                    })();
                } else if (reason === DisconnectReason.connectionReplaced || reason === 440) {
                    // Conflict — gunakan exponential backoff agar tidak loop cepat
                    const attempts = (reconnectAttempts.get(userId) || 0) + 1;
                    reconnectAttempts.set(userId, attempts);
                    const delay = Math.min(15000 * Math.pow(2, attempts - 1), 120000); // 15s, 30s, 60s, max 120s
                    console.log(`⚠️ [CONFLICT] Sesi ${userId} conflict, attempt=${attempts} reconnect dalam ${delay}ms...`);
                    sessions.delete(userId);
                    setTimeout(() => { if (!creatingSession.has(userId)) createSession(userId); }, delay);
                } else if (reason === 408 && !sock.authState.creds.registered) {
                    // QR timeout dan belum selesai pairing — jangan reconnect otomatis
                    console.log(`⏱️ [QR TIMEOUT] Sesi ${userId} belum pairing, tidak reconnect.`);
                    // Hapus creds saja (bukan seluruh folder) agar Baileys tidak crash saat masih menulis
                    try {
                        const credsFile = path.join(sessionDir, 'creds.json');
                        if (fs.existsSync(credsFile)) fs.unlinkSync(credsFile);
                    } catch(e) {}
                    sessions.delete(userId);
                } else {
                    // Disconnect sementara (network, timeout, dll) → reconnect hanya jika creds masih ada
                    const credsPath = path.join(sessionDir, 'creds.json');
                    if (!fs.existsSync(credsPath)) {
                        console.log(`🛑 [STOP] Sesi ${userId} tidak punya creds, tidak reconnect.`);
                        sessions.delete(userId);
                        return;
                    }
                    const attempts = (reconnectAttempts.get(userId) || 0) + 1;
                    reconnectAttempts.set(userId, attempts);
                    const delay = Math.min(5000 * Math.pow(2, attempts - 1), 60000); // 5s, 10s, 20s, 40s, max 60s
                    console.log(`🔁 [RECONNECT] userId=${userId} attempt=${attempts} delay=${delay}ms`);
                    setTimeout(() => createSession(userId), delay);
                }
            } else if (connection === 'open') { 
                reconnectAttempts.delete(userId); // reset backoff counter saat berhasil
                if (sessions.has(userId)) sessions.get(userId).isConnected = true;
                // Auto-distribusi apikey sesuai kuota saat WA terhubung
                (async () => {
                    try {
                        const [userRows] = await dbPool.query("SELECT apikey_quota FROM users WHERE username=? OR email=?", [userId, userId]);
                        if (userRows.length > 0) {
                            const quota = userRows[0].apikey_quota || 1;
                            const [[{owned}]] = await dbPool.query("SELECT COUNT(*) as owned FROM apikey_pool WHERE assigned_to=?", [userId]);
                            const need = quota - owned;
                            if (need > 0) {
                                const [freeKeys] = await dbPool.query("SELECT id FROM apikey_pool WHERE assigned_to IS NULL LIMIT ?", [need]);
                                for (const k of freeKeys) {
                                    await dbPool.query("UPDATE apikey_pool SET assigned_to=? WHERE id=?", [userId, k.id]);
                                }
                            }
                            const [allKeys] = await dbPool.query("SELECT api_key FROM apikey_pool WHERE assigned_to=?", [userId]);
                            const keysStr = allKeys.map(r => r.api_key).join(',');
                            const [[exists]] = await dbPool.query("SELECT COUNT(*) as c FROM wa_bot_settings WHERE username=?", [userId]);
                            if (exists.c > 0) {
                                await dbPool.query("UPDATE wa_bot_settings SET api_keys=? WHERE username=?", [keysStr, userId]);
                            } else {
                                await dbPool.query("INSERT INTO wa_bot_settings (username, api_keys, api_url, model, system_prompt, knowledge_base, delay_read, delay_typing, is_active) VALUES (?,?,'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions','gemini-2.5-flash','','','2-10','2-5',0)", [userId, keysStr]);
                            }
                            if (allKeys.length > 0) pushBotLog(userId, 'success', `🔑 ${allKeys.length} API Key aktif untuk akun ini.`);
                        }
                    } catch(e) { console.error("Auto-distribusi apikey error:", e); }
                })();
            }
        });

        const updateLidMapAndMergeDB = async (contacts) => {
            for (const c of contacts) {
                if (c.lid && c.id) {
                    const lid = jidNormalizedUser(c.lid); const realJid = jidNormalizedUser(c.id);
                    if (sessionData.lidMap.get(lid) !== realJid) {
                        sessionData.lidMap.set(lid, realJid); sessionData.jidToLidMap.set(realJid, lid);
                        try {
                            const [existingJid] = await dbPool.query("SELECT id FROM wa_contacts WHERE username = ? AND remote_jid = ?", [userId, realJid]);
                            const [existingLid] = await dbPool.query("SELECT id FROM wa_contacts WHERE username = ? AND remote_jid = ?", [userId, lid]);
                            if (existingJid.length > 0) {
                                if (existingLid.length > 0) {
                                    await dbPool.query("UPDATE wa_messages SET remote_jid = ? WHERE username = ? AND remote_jid = ?", [lid, userId, realJid]);
                                    await dbPool.query("DELETE FROM wa_contacts WHERE username = ? AND remote_jid = ?", [userId, realJid]);
                                } else {
                                    await dbPool.query("UPDATE wa_contacts SET remote_jid = ? WHERE username = ? AND remote_jid = ?", [lid, userId, realJid]);
                                    await dbPool.query("UPDATE wa_messages SET remote_jid = ? WHERE username = ? AND remote_jid = ?", [lid, userId, realJid]);
                                }
                            }
                        } catch(e) {}
                    }
                }
            }
        };

        sock.ev.on('messaging-history.set', ({ contacts }) => { if (contacts) updateLidMapAndMergeDB(contacts); });
        sock.ev.on('contacts.upsert', (contacts) => { updateLidMapAndMergeDB(contacts); });
        sock.ev.on('contacts.update', (updates) => { updateLidMapAndMergeDB(updates); });

sock.ev.on('messages.upsert', async (m) => {
    console.log("📥 [RADAR] Ada interaksi WhatsApp baru!");

            if (m.type !== 'notify') return;
            for (const msg of m.messages) {
                if (!msg.message) continue; let rawJid = msg.key.remoteJid; if (rawJid === 'status@broadcast') continue;
                let text = msg.message.conversation || msg.message.extendedTextMessage?.text || msg.message.imageMessage?.caption || "";
                let hasImage = !!msg.message.imageMessage; let actualMessageNode = msg.message;
                
                if (msg.message.ephemeralMessage) {
                    actualMessageNode = msg.message.ephemeralMessage.message;
                    text = actualMessageNode.conversation || actualMessageNode.extendedTextMessage?.text || actualMessageNode.imageMessage?.caption || text;
                    hasImage = !!actualMessageNode.imageMessage;
                }
                
                if (!text && !hasImage) continue;
                let remoteJid = jidNormalizedUser(rawJid);
                
                if (!remoteJid.includes('@lid') && !remoteJid.includes('@g.us')) {
                    if (sessionData.jidToLidMap && sessionData.jidToLidMap.has(remoteJid)) { 
                        remoteJid = sessionData.jidToLidMap.get(remoteJid); 
                    } else {
                        let cln = remoteJid.replace(/[^0-9]/g, '');
                        try {
                            const [rows] = await dbPool.query("SELECT remote_jid FROM wa_contacts WHERE username = ? AND real_number = ? LIMIT 1", [userId, cln]);
                            if (rows.length > 0) { 
                                remoteJid = rows[0].remote_jid; 
                                sessionData.jidToLidMap.set(jidNormalizedUser(rawJid), remoteJid); 
                            }
                        } catch(e) {}
                    }
                }

                const fromMe = msg.key.fromMe ? 1 : 0;
                let task = randomizerTasks.get(userId);
                if (task && task.isRunning && task.mode === 'ramah' && !fromMe && task.isWaitingForAnyReply) {
                    try {
                        const [existingContacts] = await dbPool.query("SELECT id FROM wa_contacts WHERE username=? AND remote_jid=?", [userId, remoteJid]);
                        if (existingContacts.length === 0) {
                            if (task.resolveWait) { clearTimeout(task.waitTimeout); task.resolveWait({ status: 'replied', incomingJid: remoteJid }); task.resolveWait = null; task.isWaitingForAnyReply = false; }
                        }
                    } catch (e) {}
                }
                let imagePath = "";
                if (hasImage) {
                    try {
                        const buffer = await downloadMediaMessage(msg, 'buffer', {}, { logger: pino({ level: 'silent' }) });
                        const fileName = `img_${Date.now()}.jpg`; fs.writeFileSync(path.join(uploadsDir, fileName), buffer); imagePath = `uploads/${fileName}`; 
                    } catch (err) { text = "[Gambar gagal diunduh]"; }
                }
                let dbText = hasImage ? `[IMAGE:${imagePath}] ${text}` : text;
                
                if (dbText.trim() !== '') {
                    try { await dbPool.query("INSERT INTO wa_messages (username, remote_jid, from_me, message_text) VALUES (?, ?, ?, ?)", [userId, remoteJid, fromMe, dbText]); } catch (e) { console.error("❌ ERROR PROSES AI:", e); }

                    // Kirim push notification saat ada pesan masuk
                    if (!fromMe) {
                        const senderNum = remoteJid.replace(/[^0-9]/g, '');
                        const notifBody = text ? text.substring(0, 80) : '📷 Gambar';
                        sendPushNotification(userId, `Pesan dari ${senderNum}`, notifBody);
                    }

                    if (!fromMe) {
                        try {
                            const [botSettings] = await dbPool.query("SELECT * FROM wa_bot_settings WHERE username = ? AND is_active = 1", [userId]);
                            if (botSettings.length === 0) continue;
                            const settings = botSettings[0];

                            // 1. Cek blacklist
                            const phoneNum = remoteJid.replace(/@.*$/, '');
                            const [blRows] = await dbPool.query("SELECT id FROM blacklist_numbers WHERE username=? AND phone_number=?", [userId, phoneNum]);
                            if (blRows.length > 0) continue;

                            // 2. Cek jam aktif
                            const [schedRows] = await dbPool.query("SELECT * FROM bot_schedule WHERE username=?", [userId]);
                            if (schedRows.length > 0) {
                                const sched = schedRows[0];
                                const now = new Date();
                                // getDay(): 0=Minggu,1=Senin,...,6=Sabtu → konversi ke 1=Senin...7=Minggu
                                const jsDay = now.getDay();
                                const dayNum = jsDay === 0 ? 7 : jsDay;
                                const inActiveDays = sched.active_days.includes(String(dayNum));
                                const nowTime = now.toTimeString().slice(0, 8);
                                const inActiveHours = nowTime >= sched.start_time && nowTime <= sched.end_time;
                                if (!inActiveDays || !inActiveHours) {
                                    if (sched.off_reply) {
                                        const readDelay = getRandomDelay(settings.delay_read, 2000, 10000);
                                        await new Promise(r => setTimeout(r, readDelay));
                                        await sock.readMessages([msg.key]);
                                        await sock.sendPresenceUpdate('composing', remoteJid);
                                        await new Promise(r => setTimeout(r, getRandomDelay(settings.delay_typing, 2000, 5000)));
                                        await sock.sendPresenceUpdate('paused', remoteJid);
                                        await sock.sendMessage(remoteJid, { text: sched.off_reply });
                                        await dbPool.query("INSERT INTO wa_messages (username, remote_jid, from_me, message_text) VALUES (?,?,1,?)", [userId, remoteJid, sched.off_reply]);
                                        await dbPool.query("INSERT INTO bot_activity_logs (username, log_type, message) VALUES (?,?,?)", [userId, 'info', `[off_reply] → ${remoteJid}`]);
                                    }
                                    continue;
                                }
                            }

                            const readDelay = getRandomDelay(settings.delay_read, 2000, 10000);
                            await new Promise(resolve => setTimeout(resolve, readDelay));
                            await sock.readMessages([msg.key]);

                            // Cek keyword auto-reply sebelum AI
                            const lowerText = text.toLowerCase();
                            const [ikRows] = await dbPool.query("SELECT keyword FROM ignored_keywords WHERE username=?", [userId]);
                            if (ikRows.find(r => lowerText.includes(r.keyword.toLowerCase()))) {
                                pushBotLog(userId, 'info', `🚫 Pesan diabaikan (pengecualian) dari ${remoteJid.split('@')[0]}`);
                                continue;
                            }
                            const [kwRows] = await dbPool.query("SELECT keyword, reply FROM keyword_replies WHERE username=?", [userId]);
                            const kwMatch = kwRows.find(r => lowerText.includes(r.keyword.toLowerCase()));
                            if (kwMatch) {
                                await sock.sendPresenceUpdate('composing', remoteJid);
                                await new Promise(r => setTimeout(r, getRandomDelay(settings.delay_typing, 1000, 3000)));
                                await sock.sendPresenceUpdate('paused', remoteJid);
                                await sock.sendMessage(remoteJid, { text: kwMatch.reply });
                                await dbPool.query("INSERT INTO wa_messages (username, remote_jid, from_me, message_text) VALUES (?,?,1,?)", [userId, remoteJid, kwMatch.reply]);
                                pushBotLog(userId, 'info', `🔑 Keyword match "${kwMatch.keyword}" → ${remoteJid.split('@')[0]}`);
                                continue;
                            }

                            // AI reply
                            const aiReply = await getAIReply(userId, remoteJid, text, settings);
                            if (aiReply) {
                                await sock.sendPresenceUpdate('composing', remoteJid);
                                const typingDelay = getRandomDelay(settings.delay_typing, 2000, 5000);
                                await new Promise(resolve => setTimeout(resolve, typingDelay));
                                await sock.sendPresenceUpdate('paused', remoteJid);
                                let sendPayload = { text: aiReply };
                                const preview = await getLinkPreview(aiReply);
                                if (preview) sendPayload.contextInfo = { externalAdReply: preview };
                                await sock.sendMessage(remoteJid, sendPayload);
                                await dbPool.query("INSERT INTO wa_messages (username, remote_jid, from_me, message_text) VALUES (?, ?, 1, ?)", [userId, remoteJid, aiReply]);
                                // 5. Log AI reply
                                await dbPool.query("INSERT INTO bot_activity_logs (username, log_type, message) VALUES (?,?,?)", [userId, 'info', `[ai] → ${remoteJid}`]);
                            }
                        } catch (e) { console.error("❌ ERROR PROSES BOT:", e); }
                    }
                }
            }
        });
        return sock;
    } catch (err) {
        console.error(`❌ [createSession] Error untuk userId=${userId}:`, err?.message || err);
        // Jadwalkan retry agar tidak stuck jika error terjadi sebelum socket dibuat
        const attempts = (reconnectAttempts.get(userId) || 0) + 1;
        reconnectAttempts.set(userId, attempts);
        const delay = Math.min(5000 * Math.pow(2, attempts - 1), 60000);
        const sessionDir2 = path.join(sessionsDir, hashUserId(userId));
        const credsPath2 = path.join(sessionDir2, 'creds.json');
        if (fs.existsSync(credsPath2)) {
            console.log(`🔁 [RETRY] userId=${userId} attempt=${attempts} delay=${delay}ms`);
            setTimeout(() => createSession(userId), delay);
        }
    }
    finally { creatingSession.delete(userId); }
}

async function initAllSessions() { 
    if (fs.existsSync(sessionsDir)) {
        const folders = fs.readdirSync(sessionsDir); 
        for (const folder of folders) { 
            const folderPath = path.join(sessionsDir, folder);
            const credsPath = path.join(folderPath, 'creds.json');
            const userIdFile = path.join(folderPath, '_userid.txt');

            if (!fs.existsSync(credsPath)) {
                // Hapus folder kosong agar tidak menyebabkan QR loop
                try { fs.rmSync(folderPath, { recursive: true, force: true }); } catch(e) {}
                continue;
            }
            // Hanya load session yang sudah registered (pairing selesai)
            try {
                const creds = JSON.parse(fs.readFileSync(credsPath, 'utf8'));
                if (!creds.registered) {
                    // Belum selesai pairing, hapus folder agar tidak loop
                    try { fs.rmSync(folderPath, { recursive: true, force: true }); } catch(e) {}
                    continue;
                }
            } catch(e) { continue; }

            // Baca userId asli dari file _userid.txt
            let userId = folder; // fallback ke folder name
            if (fs.existsSync(userIdFile)) {
                try { userId = fs.readFileSync(userIdFile, 'utf8').trim(); } catch(e) {}
            }
            await createSession(userId); 
        } 
    }
}
initAllSessions();

// Zombie connection detector: cek setiap 20 detik apakah session yang "connected" masih hidup
setInterval(async () => {
    for (const [userId, sessionData] of sessions.entries()) {
        const ws = sessionData.sock?.ws;
        const wsReady = ws?.socket?.readyState ?? ws?.readyState;
        if (ws && wsReady !== 1) {
            if (sessionData.isConnected) {
                console.log(`🧟 [ZOMBIE] userId=${userId} wsReady=${wsReady}, force reconnect`);
            }
            sessionData.isConnected = false;
            sessions.delete(userId);
            if (!creatingSession.has(userId)) {
                // Hanya reconnect jika creds.json ada (sesi sudah pernah pairing)
                const credsPath = path.join(sessionsDir, hashUserId(userId), 'creds.json');
                if (fs.existsSync(credsPath)) {
                    reconnectAttempts.delete(userId);
                    createSession(userId);
                } else {
                    console.log(`🛑 [ZOMBIE] userId=${userId} tidak punya creds, skip reconnect.`);
                }
            }
        }
    }
}, 20_000);

// ===== WEB PUSH =====
async function sendPushNotification(userId, title, body) {
    try {
        const [rows] = await dbPool.query("SELECT subscription FROM push_subscriptions WHERE username=?", [userId]);
        for (const row of rows) {
            try {
                await webpush.sendNotification(JSON.parse(row.subscription), JSON.stringify({ title, body }));
            } catch(e) {
                if (e.statusCode === 410 || e.statusCode === 404) {
                    // Subscription expired, hapus
                    await dbPool.query("DELETE FROM push_subscriptions WHERE username=? AND subscription=?", [userId, row.subscription]);
                }
            }
        }
    } catch(e) {}
}

app.get('/api/vapid-public-key', (req, res) => {
    res.json({ publicKey: process.env.VAPID_PUBLIC_KEY });
});

app.post('/api/push-subscribe', async (req, res) => {
    const { userId, subscription } = req.body;
    if (!userId || !subscription) return res.json({ success: false });
    try {
        const endpoint = subscription.endpoint || '';
        await dbPool.query(
            "INSERT INTO push_subscriptions (username, endpoint, subscription) VALUES (?,?,?) ON DUPLICATE KEY UPDATE subscription=VALUES(subscription)",
            [userId, endpoint, JSON.stringify(subscription)]
        );
        res.json({ success: true });
    } catch(e) { res.json({ success: false }); }
});

app.post('/api/push-unsubscribe', async (req, res) => {
    const { userId, endpoint } = req.body;
    if (!userId) return res.json({ success: false });
    try {
        await dbPool.query("DELETE FROM push_subscriptions WHERE username=? AND endpoint=?", [userId, endpoint || '']);
        res.json({ success: true });
    } catch(e) { res.json({ success: false }); }
});


app.post('/api/get-pairing-code', async (req, res) => {
    let { phoneNumber, userId } = req.body; 
    if (!userId) return res.json({ success: false, message: "Akses Ditolak." }); 
    phoneNumber = (phoneNumber || "").replace(/[^0-9]/g, '');
    try {
        let sessionData = sessions.get(userId); 
        if (!sessionData && sessions.size >= MAX_SESSIONS) { 
            return res.json({ success: false, message: `Kapasitas Server Penuh!` }); 
        }
        
        // --- FIX LOOP BUG: Selalu mulai dengan kondisi bersih jika belum terdaftar ---
        if (sessionData && !sessionData.sock.authState.creds.registered) {
            try { sessionData.sock.ev.removeAllListeners(); sessionData.sock.ws?.close(); } catch(e){} 
            sessions.delete(userId); 
            const sessionPath = path.join(sessionsDir, hashUserId(userId));
            try {
                const credsFile = path.join(sessionPath, 'creds.json');
                if (fs.existsSync(credsFile)) fs.unlinkSync(credsFile);
            } catch(e){}
            sessionData = null;
        }
        
        if (!sessionData) {
            await createSession(userId);
            // Tunggu sampai socket siap (max 15 detik)
            for (let i = 0; i < 30; i++) {
                await new Promise(resolve => setTimeout(resolve, 500));
                sessionData = sessions.get(userId);
                if (sessionData?.sock?.ws?.socket?.readyState === 1) break; // WebSocket OPEN
            }
            sessionData = sessions.get(userId);
        }
        const sock = sessionData?.sock;
        if (!sock) {
            return res.json({ success: false, message: "Gagal membuat sesi, coba lagi." });
        }
        if (!sock.authState.creds.registered) { 
            let code = await sock.requestPairingCode(phoneNumber); 
            res.json({ success: true, code: code?.match(/.{1,4}/g)?.join("-") || code }); 
        } else { 
            res.json({ success: true, message: "ALREADY_CONNECTED" }); 
        }
    } catch (error) { 
        res.json({ success: false, message: error.message }); 
    }
});

app.get('/api/check-status', async (req, res) => { 
    const userId = req.query.userId; 
    if (!userId) return res.json({ connected: false }); 
    let sessionData = sessions.get(userId); 
    res.json({ connected: (sessionData && sessionData.isConnected) || false }); 
});

app.post('/api/send-message', async (req, res) => {
    let { userId, targetNumber, text, image } = req.body; 
    if (!userId) return res.json({ success: false, message: "Akses Ditolak." });
    let sessionData = sessions.get(userId); 
    if (!sessionData || !sessionData.isConnected) { 
        return res.json({ success: false, message: "WA terputus." }); 
    }
    try {
        let jid = targetNumber; 
        if (!jid.includes('@')) { jid = targetNumber.replace(/[^0-9]/g, '') + '@s.whatsapp.net'; }
        if (!jid.includes('@lid') && !jid.includes('@g.us')) { 
            const [waStatus] = await sessionData.sock.onWhatsApp(jid); 
            if (!waStatus || !waStatus.exists) { 
                return res.json({ success: false, message: "Nomor tidak terdaftar" }); 
            } 
        }
        await sessionData.sock.sendPresenceUpdate('composing', jid); 
        await new Promise(resolve => setTimeout(resolve, 500)); 
        await sessionData.sock.sendPresenceUpdate('paused', jid);
        let payload = { text: text };
        if (image) { 
            const base64Data = image.replace(/^data:image\/\w+;base64,/, ""); 
            payload = { image: Buffer.from(base64Data, 'base64'), caption: text }; 
        } else { 
            const preview = await getLinkPreview(text); 
            if (preview) payload.contextInfo = { externalAdReply: preview }; 
        }
        await sessionData.sock.sendMessage(jid, payload); 
        res.json({ success: true, message: "Terkirim" });
    } catch (e) { res.json({ success: false, message: e.message }); }
});

app.post('/api/reset-wa', async (req, res) => {
    let { userId } = req.body; 
    if (!userId) return res.json({ success: false, message: "Akses Ditolak." }); 
    let sessionData = sessions.get(userId);
    if (sessionData && sessionData.sock) { try { await sessionData.sock.logout(); } catch (e) {} }
    const sessionPath = path.join(sessionsDir, hashUserId(userId)); 
    try { if (fs.existsSync(sessionPath)) fs.rmSync(sessionPath, { recursive: true, force: true }); } catch (e) {}
    sessions.delete(userId);
    reconnectAttempts.delete(userId);
    // Lepas apikey dari user saat reset
    try {
        await dbPool.query("UPDATE apikey_pool SET assigned_to=NULL WHERE assigned_to=?", [userId]);
        await dbPool.query("UPDATE wa_bot_settings SET api_keys='' WHERE username=?", [userId]);
    } catch(e) {}
    res.json({ success: true, message: "Sesi berhasil direset." });
});

app.post('/api/reconnect', async (req, res) => {
    let { userId } = req.body;
    if (!userId) return res.json({ success: false, message: "Akses Ditolak." });
    const sessionData = sessions.get(userId);
    if (sessionData && sessionData.isConnected) return res.json({ success: true, message: "Sudah terhubung." });
    if (creatingSession.has(userId)) return res.json({ success: true, message: "Sedang menghubungkan..." });
    const sessionDir = path.join(sessionsDir, hashUserId(userId));
    const credsPath = path.join(sessionDir, 'creds.json');
    if (!fs.existsSync(credsPath)) return res.json({ success: false, message: "Belum ada sesi tersimpan." });
    reconnectAttempts.delete(userId);
    createSession(userId);
    res.json({ success: true, message: "Reconnect dimulai." });
});

app.post('/api/update-profile', async (req, res) => {
    let { userId, statusText, base64Image } = req.body; 
    if (!userId) return res.json({ success: false, message: "Akses Ditolak." });
    let sessionData = sessions.get(userId); 
    if (!sessionData) return res.json({ success: false, message: "Sesi WA tidak aktif." });
    try {
        const sock = sessionData.sock; 
        const jid = sock.user.id.split(':')[0] + '@s.whatsapp.net'; 
        if (statusText) await sock.updateProfileStatus(statusText);
        if (base64Image) { 
            const base64Data = base64Image.replace(/^data:image\/\w+;base64,/, ""); 
            await sock.updateProfilePicture(jid, Buffer.from(base64Data, 'base64')); 
        }
        res.json({ success: true });
    } catch (error) { res.json({ success: false, message: error.message }); }
});

app.get('/api/get-my-pic', async (req, res) => {
    const userId = req.query.userId; 
    if (!userId) return res.json({ success: false, message: "Akses Ditolak." }); 
    let sessionData = sessions.get(userId);
    if (sessionData && sessionData.isConnected) {
        try { 
            const jid = sessionData.sock.user.id.split(':')[0] + '@s.whatsapp.net'; 
            const url = await sessionData.sock.profilePictureUrl(jid, 'image'); 
            return res.json({ success: true, url: url }); 
        } catch (e) { return res.json({ success: false, message: "Gambar tidak diset" }); }
    }
    res.json({ success: false, message: "Belum terhubung" });
});

app.get('/api/bot-logs', (req, res) => { 
    const userId = req.query.userId; 
    if (!userId) return res.json({ success: false, logs: [] }); 
    const logs = botLogsStore.get(userId) || []; 
    res.json({ success: true, logs: logs }); 
});

app.post('/api/start-randomizer', async (req, res) => {
    let { userId, mode, replyText, timeoutSec, prefix, targetSuccessCount, text, image, delayStr, replyDelayStr } = req.body; 
    if (!userId) return res.json({ success: false, message: "Akses Ditolak." });
    if (randomizerTasks.has(userId) && randomizerTasks.get(userId).isRunning) { 
        return res.json({ success: false, message: "Masih berjalan!" }); 
    }
    randomizerTasks.set(userId, { isRunning: true, logs: [], successCount: 0, attemptCount: 0, mode: mode || 'brutal', replyText: replyText || '', timeoutSec: parseInt(timeoutSec) || 100, isWaitingForAnyReply: false, resolveWait: null, waitTimeout: null, targetSuccessCount: parseInt(targetSuccessCount), delayStr: delayStr || '15-35', replyDelayStr: replyDelayStr || '10-15' });
    res.json({ success: true }); 
    runBackgroundRandomizer(userId, prefix, text, image);
});

app.post('/api/stop-randomizer', (req, res) => { 
    const userId = req.body.userId; 
    if (!userId) return res.json({ success: false, message: "Akses Ditolak." }); 
    let task = randomizerTasks.get(userId); 
    if (task) { 
        task.isRunning = false; 
        if (task.resolveWait) { clearTimeout(task.waitTimeout); task.resolveWait({ status: 'timeout' }); } 
    } 
    res.json({ success: true }); 
});

app.get('/api/status-randomizer', (req, res) => { 
    const userId = req.query.userId; 
    if (!userId) return res.json({ isActive: false, data: null }); 
    let task = randomizerTasks.get(userId); 
    res.json({ isActive: task?.isRunning || false, data: task || null }); 
});

async function runBackgroundRandomizer(userId, prefix, text, image) {
    let task = randomizerTasks.get(userId); let sessionData = sessions.get(userId);
    let remainingLength = 13 - prefix.length; let maxCombinations = 1;
    if (remainingLength > 0) { maxCombinations = Math.pow(10, remainingLength); } else { remainingLength = 0; maxCombinations = 1; }
    const pushLog = (type, msg) => { task.logs.push({ type: type, text: msg }); if (task.logs.length > 50) task.logs.shift(); };
    pushLog('info', `🚀 Memulai pencarian (Mode: ${task.mode === 'ramah' ? 'Ramah' : 'Brutal'})...`);

    let sendPayload = { text: text };
    if (task.mode === 'brutal' && image) { 
        const base64Data = image.replace(/^data:image\/\w+;base64,/, ""); 
        sendPayload = { image: Buffer.from(base64Data, 'base64'), caption: text }; 
    } else { 
        const preview = await getLinkPreview(text); 
        if (preview) sendPayload.contextInfo = { externalAdReply: preview }; 
    }
    const checkedNumbers = new Set();

    while (task.isRunning) {
        if (task.successCount >= task.targetSuccessCount) { task.isRunning = false; pushLog('finish', `🏁 Selesai! Berhasil mendapat ${task.targetSuccessCount} target aktif.`); break; }
        if (!sessionData || !sessionData.isConnected) { task.isRunning = false; pushLog('error', `❌ WhatsApp Terputus`); break; }
        if (checkedNumbers.size >= maxCombinations) { task.isRunning = false; pushLog('finish', `🛑 Berhenti: Semua kemungkinan nomor (${maxCombinations}) sudah dicek.`); break; }
        let testNumber = ''; let safetyCounter = 0;
        do {
            let randomSuffix = ''; 
            for(let j=0; j<remainingLength; j++) { randomSuffix += Math.floor(Math.random() * 10).toString(); }
            testNumber = prefix + randomSuffix; safetyCounter++;
        } while (checkedNumbers.has(testNumber) && safetyCounter < 5000);

        checkedNumbers.add(testNumber); let jid = testNumber + '@s.whatsapp.net';
        task.attemptCount++; pushLog('info', `🔍 Cek ke-${task.attemptCount}: ${testNumber}`); let isSuccess = false;

        try {
            const [waStatus] = await sessionData.sock.onWhatsApp(jid); 
            if (!task.isRunning) break;
            if (waStatus && waStatus.exists) {
                await sessionData.sock.sendMessage(jid, sendPayload);
                try {
                    let dbMsg = (task.mode === 'brutal' && image) ? `[IMAGE:Pesan_Media] ${text}` : text;
                    const [rows] = await dbPool.query("SELECT remote_jid FROM wa_contacts WHERE username = ? AND real_number = ?", [userId, testNumber]);
                    let targetDbJid = jid; if (rows.length > 0) { targetDbJid = rows[0].remote_jid; } 
                    await dbPool.query("INSERT INTO wa_messages (username, remote_jid, from_me, message_text) VALUES (?, ?, 1, ?)", [userId, targetDbJid, dbMsg]);
                } catch(e) {}
                isSuccess = true;
            } else { pushLog('error', `❌ ${testNumber} (Mati)`); }
        } catch (error) { pushLog('error', `❌ ${testNumber} (Error Koneksi)`); }

        if (!task.isRunning) break;

        if (isSuccess) {
            if (task.mode === 'ramah') {
                pushLog('info', `⏳ Menunggu balasan dari target (Maks ${task.timeoutSec}d)...`);
                const waitResult = await new Promise((resolve) => {
                    task.isWaitingForAnyReply = true; task.resolveWait = resolve;
                    task.waitTimeout = setTimeout(() => { task.isWaitingForAnyReply = false; task.resolveWait = null; resolve({ status: 'timeout' }); }, task.timeoutSec * 1000);
                });

                if (waitResult.status === 'replied') {
                    const replyJid = waitResult.incomingJid; 
                    try {
                        task.successCount++; pushLog('success', `💬 DIBALAS OLEH ${replyJid.split('@')[0]}! (${task.successCount}/${task.targetSuccessCount}) Disimpan.`);
                        await dbPool.query("INSERT INTO wa_contacts (username, remote_jid, real_number, contact_name) VALUES (?,?,?,?)", [userId, replyJid, testNumber, "Leads_"+testNumber]);
                        
                        if (task.replyText && task.replyText.trim() !== '') {
                            const replyWaitTime = getRandomDelay(task.replyDelayStr, 10000, 15000);
                            pushLog('info', `⏳ Jeda Balasan: Menunggu ${(replyWaitTime/1000).toFixed(1)} detik...`); 
                            await new Promise(r => setTimeout(r, replyWaitTime));
                            pushLog('info', `📩 Mengirim pesan kedua (Follow-up)...`);
                            await sessionData.sock.sendPresenceUpdate('composing', replyJid); 
                            await new Promise(r => setTimeout(r, 2500)); 
                            await sessionData.sock.sendPresenceUpdate('paused', replyJid);

                            let replyPayload = { text: task.replyText };
                            if (image) { 
                                const base64Data = image.replace(/^data:image\/\w+;base64,/, ""); 
                                replyPayload = { image: Buffer.from(base64Data, 'base64'), caption: task.replyText }; 
                            } else { 
                                const replyPreview = await getLinkPreview(task.replyText); 
                                if (replyPreview) replyPayload.contextInfo = { externalAdReply: preview }; 
                            }
                            await sessionData.sock.sendMessage(replyJid, replyPayload);
                            let dbReplyMsg = image ? `[IMAGE:Pesan_Media] ${task.replyText}` : task.replyText;
                            await dbPool.query("INSERT INTO wa_messages (username, remote_jid, from_me, message_text) VALUES (?, ?, 1, ?)", [userId, replyJid, dbReplyMsg]);
                        }
                    } catch(e) { pushLog('error', `❌ Terjadi kesalahan database saat menyimpannya.`); }
                } else { pushLog('error', `⏰ Target ${testNumber} Diabaikan (Timeout ${task.timeoutSec}d habis)`); }
            } else {
                task.successCount++; pushLog('success', `✅ ${testNumber} Aktif! (${task.successCount}/${task.targetSuccessCount})`);
                if (task.successCount < task.targetSuccessCount) {
                    const waitTime = getRandomDelay(task.delayStr, 15000, 35000); 
                    pushLog('info', `⏳ Menunggu ${(waitTime/1000).toFixed(1)} detik...`); 
                    await new Promise(resolve => setTimeout(resolve, waitTime));
                }
            }
        } else { await new Promise(resolve => setTimeout(resolve, 1000)); }
    }
    if(!task.isRunning && task.successCount < task.targetSuccessCount && checkedNumbers.size < maxCombinations) { 
        pushLog('finish', `🛑 Dihentikan paksa. Terkumpul: ${task.successCount} dari ${task.targetSuccessCount}`); 
    }
}

const MAX_UPLOADS_BYTES = 300 * 1024 * 1024; // 300 MB
function cleanUploadsBySize() {
    if (!fs.existsSync(uploadsDir)) return;
    const files = fs.readdirSync(uploadsDir)
        .map(f => { const fp = path.join(uploadsDir, f); return { fp, mtime: fs.statSync(fp).mtimeMs, size: fs.statSync(fp).size }; })
        .sort((a, b) => a.mtime - b.mtime);
    let total = files.reduce((s, f) => s + f.size, 0);
    for (const f of files) {
        if (total <= MAX_UPLOADS_BYTES) break;
        try { fs.unlinkSync(f.fp); total -= f.size; console.log(`[cleanup] Hapus: ${f.fp}`); } catch (e) {}
    }
}
setInterval(cleanUploadsBySize, 60 * 60 * 1000); // cek setiap 1 jam
cleanUploadsBySize(); // jalankan saat server start

const HARI_SIMPAN = 14;
setInterval(async () => { 
    try { 
        const sekarang = Date.now(); const batasWaktu = HARI_SIMPAN * 24 * 60 * 60 * 1000; 
        if (fs.existsSync(uploadsDir)) { 
            fs.readdirSync(uploadsDir).forEach(file => { 
                const filePath = path.join(uploadsDir, file); 
                if (sekarang - fs.statSync(filePath).mtimeMs > batasWaktu) fs.unlinkSync(filePath); 
            }); 
        } 
        await dbPool.query(`DELETE FROM wa_messages WHERE timestamp < NOW() - INTERVAL ${HARI_SIMPAN} DAY`); 
    } catch (error) {} 
}, 24 * 60 * 60 * 1000);

// Endpoint statistik
app.get('/api/stats', async (req, res) => {
    const userId = req.query.userId;
    if (!userId) return res.json({ success: false });
    try {
        const [[{total_in}]] = await dbPool.query("SELECT COUNT(*) as total_in FROM wa_messages WHERE username=? AND from_me=0", [userId]);
        const [[{total_out}]] = await dbPool.query("SELECT COUNT(*) as total_out FROM wa_messages WHERE username=? AND from_me=1", [userId]);
        const [[{total_contacts}]] = await dbPool.query("SELECT COUNT(*) as total_contacts FROM wa_contacts WHERE username=?", [userId]);
        const [daily] = await dbPool.query("SELECT DATE(timestamp) as date, SUM(from_me=0) as incoming, SUM(from_me=1) as outgoing FROM wa_messages WHERE username=? AND timestamp >= NOW() - INTERVAL 7 DAY GROUP BY DATE(timestamp) ORDER BY date ASC", [userId]);
        res.json({ success: true, total_in, total_out, total_contacts, daily });
    } catch(e) { res.json({ success: false }); }
});

const PORT = process.env.PORT || 3000; 
app.listen(PORT, '0.0.0.0', () => console.log(`Server berjalan di port ${PORT}`));

