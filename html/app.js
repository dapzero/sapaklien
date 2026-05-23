// === FILE: app.js ===

function toggleMobileMenu() {
    const menu = document.getElementById('mobileMenu');
    const overlay = document.getElementById('menuOverlay');
    if (menu) menu.classList.toggle('active');
    if (overlay) overlay.classList.toggle('active');
}

function switchPage(pageId, trigger = 'user') {
    if (pageId === 'statistik') pageId = 'laporan';
    const u = AppConfig.currentUser;
    localStorage.setItem('wa_active_page_' + u, pageId);
    document.documentElement.setAttribute('data-active-page', pageId);

    const pricingEl = document.getElementById('page_pricing');
    const chatPanel = document.getElementById('mainContentArea');
    const inboxPanel = document.getElementById('inboxListPanel');

    if (pageId === 'pricing') {
        if (pricingEl) pricingEl.style.display = 'block';
        if (chatPanel) chatPanel.style.display = 'none';
        if (inboxPanel) inboxPanel.style.display = 'none';
    } else if (pageId === 'chat') {
        if (pricingEl) pricingEl.style.display = 'none';
        if (chatPanel) chatPanel.style.display = 'flex';
        if (inboxPanel) inboxPanel.style.display = 'flex';
    } else {
        if (pricingEl) pricingEl.style.display = 'none';
        if (chatPanel) chatPanel.style.display = 'flex';
        if (inboxPanel) inboxPanel.style.display = 'none';
    }

    if (window.innerWidth <= 768) {
        if (pageId === 'chat' && trigger === 'user') {
            closeActiveChat();
        }
        if (trigger === 'user') {
            const menu = document.getElementById('mobileMenu');
            if(menu && menu.classList.contains('active')) toggleMobileMenu();
        }
    }
    if (pageId === 'laporan') loadStats();
}

function toggleImportArea() {
    const area = document.getElementById('importAreaForm');
    if (area.style.display === 'none') {
        area.style.display = 'block';
    } else {
        area.style.display = 'none';
    }
}

function confirmDelete(formElement) {
    showCustomConfirm("Hapus Kontak?", "Apakah Anda yakin ingin menghapus kontak ini dari database?", "danger", function() {
        formElement.submit();
    });
}

let currentTab = 'saved';
function switchTab(tab) {
    const u = AppConfig.currentUser;
    currentTab = tab; 
    localStorage.setItem('wa_spacer_active_tab_' + u, tab);
    document.querySelectorAll('.tabs-inbox:not(#randTabRow) .tab-inbox-btn').forEach(b => b.classList.remove('active'));
    let activeBtn = document.getElementById('tabBtn_' + tab);
    if(activeBtn) activeBtn.classList.add('active');
    document.getElementById('listSaved').style.display = tab === 'saved' ? 'block' : 'none';
    document.getElementById('listUnsaved').style.display = tab === 'unsaved' ? 'block' : 'none';
}

let isRandRunning = false;
function switchRandTab(mode) {
    const u = AppConfig.currentUser;
    if (isRandRunning) return; 
    document.getElementById('activeRandMode').value = mode;
    localStorage.setItem('wa_leads_mode_' + u, mode);
    
    document.querySelectorAll('#randTabRow .tab-inbox-btn').forEach(b => {
        b.classList.remove('active');
        b.style.color = ''; b.style.borderBottomColor = 'transparent';
    });
    let activeTab = document.getElementById('tabRand_' + mode);
    if(activeTab) {
        activeTab.classList.add('active');
        if(mode === 'brutal') {
            activeTab.style.color = '#1877f2'; activeTab.style.borderBottomColor = '#1877f2';
        } else {
            activeTab.style.color = '#1877f2'; activeTab.style.borderBottomColor = '#1877f2';
        }
    }
    document.getElementById('content_brutal').style.display = (mode === 'brutal' ? 'block' : 'none');
    document.getElementById('content_ramah').style.display = (mode === 'ramah' ? 'block' : 'none');
}

function switchBcTab(mode) {
    const u = AppConfig.currentUser;
    document.getElementById('activeBcMode').value = mode;
    localStorage.setItem('wa_bc_mode_' + u, mode);
    document.querySelectorAll('#bcTabRow .tab-inbox-btn').forEach(b => {
        b.classList.remove('active');
        b.style.color = ''; b.style.borderBottomColor = 'transparent';
    });
    const activeTab = document.getElementById('tabBc_' + mode);
    if (activeTab) {
        activeTab.classList.add('active');
        if (mode === 'brutal') { activeTab.style.color = '#1877f2'; activeTab.style.borderBottomColor = '#1877f2'; }
        else { activeTab.style.color = '#1877f2'; activeTab.style.borderBottomColor = '#1877f2'; }
    }
    document.getElementById('bc_content_brutal').style.display = (mode === 'brutal' ? 'block' : 'none');
    document.getElementById('bc_content_ramah').style.display = (mode === 'ramah' ? 'block' : 'none');
    const templateEl = document.getElementById('bc_content_template');
    if (templateEl) templateEl.style.display = (mode === 'template' ? 'block' : 'none');
    const btnBc = document.getElementById('btnBc');
    const btnBcStop = document.getElementById('btnBcStop');
    if (btnBc) btnBc.style.display = (mode === 'template' ? 'none' : '');
    if (btnBcStop) btnBcStop.style.display = 'none';
    if (mode === 'template') loadTemplates();
}

function initFormCache() {
    const u = AppConfig.currentUser;
    const fieldsToCache = [
        'randPrefix', 'randCount', 'randDelay', 'randTextBrutal', 'randTextRamah', 'randReplyText',
        'bcNumbers', 'bcDelay', 'bcTextBrutal', 'bcTextRamah', 'bcTimeout', 'bcReplyDelay', 'bcReplyText',
        'bot_api_url', 'bot_api_keys', 'bot_model', 'bot_delay_read', 'bot_delay_typing', 'bot_system_prompt', 'bot_knowledge_base'
    ]; // ----------------------------^ KITA TAMBAHKAN DI SINI
    fieldsToCache.forEach(id => {
        const el = document.getElementById(id);
        if(el) {
            const cacheKey = 'wa_cache_' + u + '_' + id;
            const savedVal = localStorage.getItem(cacheKey);
            
            if(savedVal !== null && savedVal !== "") {
                el.value = savedVal;
            }
            
            el.addEventListener('input', () => {
                localStorage.setItem(cacheKey, el.value);
            });
        }
    });
}

function getDelayMs(dStr, defMin, defMax) {
    if(!dStr || !dStr.includes('-')) { const val = parseInt(dStr) * 1000; return isNaN(val) ? defMin : val; }
    const p = dStr.split('-'); let min = parseInt(p[0]) * 1000; let max = parseInt(p[1]) * 1000;
    if(isNaN(min) || isNaN(max)) return defMin; if(min > max) { let t = min; min = max; max = t; }
    return Math.floor(Math.random() * (max - min + 1)) + min;
}

async function getBase64(file) { 
    return new Promise((r, j) => { const rd = new FileReader(); rd.readAsDataURL(file); rd.onload=()=>r(rd.result); rd.onerror=e=>j(e); }); 
}

// Kompres gambar sebelum dikirim: resize ke max 1200px, kualitas 0.75
async function compressImage(file, maxDim = 1200, quality = 0.75) {
    return new Promise((resolve) => {
        const reader = new FileReader();
        reader.onload = e => {
            const img = new Image();
            img.onload = () => {
                let w = img.width, h = img.height;
                if (w > maxDim || h > maxDim) {
                    const ratio = w > h ? maxDim / w : maxDim / h;
                    w = Math.round(w * ratio); h = Math.round(h * ratio);
                }
                const canvas = document.createElement('canvas');
                canvas.width = w; canvas.height = h;
                canvas.getContext('2d').drawImage(img, 0, 0, w, h);
                resolve(canvas.toDataURL('image/jpeg', quality));
            };
            img.src = e.target.result;
        };
        reader.readAsDataURL(file);
    });
}

function showCustomConfirm(title, message, iconType, callback) {
    document.getElementById('confirmTitle').innerText = title; document.getElementById('confirmMessage').innerText = message;
    const icon = document.getElementById('confirmIcon'); const btn = document.getElementById('btnConfirmOk');
    const wrap = icon.parentElement;
    if(iconType === 'danger') { icon.className='fa-solid fa-triangle-exclamation'; icon.style.color='#ef4444'; btn.style.background='#ef4444'; btn.innerText='Ya, Lanjutkan'; wrap.style.background='#fef2f2'; }
    else if(iconType === 'warning') { icon.className='fa-solid fa-right-from-bracket'; icon.style.color='#f97316'; btn.style.background='#f97316'; btn.innerText='Ya, Keluar'; wrap.style.background='#fff7ed'; }
    else { icon.className='fa-solid fa-circle-question'; icon.style.color='#3b82f6'; btn.style.background='#3b82f6'; btn.innerText='Ya'; wrap.style.background='#eff6ff'; }
    document.getElementById('customConfirmModal').style.display = 'flex';
    btn.onclick = function() { document.getElementById('customConfirmModal').style.display='none'; callback(); };
}

function showCustomAlert(title, message, type) {
    document.getElementById('alertTitle').innerText = title; document.getElementById('alertMessage').innerText = message;
    const icon = document.getElementById('alertIcon'); const wrap = document.getElementById('alertIconWrap');
    if(type === 'error') { icon.className='fa-solid fa-circle-xmark'; icon.style.color='#ef4444'; wrap.style.background='#fef2f2'; }
    else { icon.className='fa-solid fa-circle-check'; icon.style.color='#22c55e'; wrap.style.background='#f0fdf4'; }
    document.getElementById('customAlertModal').style.display = 'flex';
}

function togglePasswordVisibility(inputId, iconElement) {
    const input = document.getElementById(inputId);
    if (input.type === "password") {
        input.type = "text";
        iconElement.classList.remove('fa-eye-slash');
        iconElement.classList.add('fa-eye');
        iconElement.style.color = 'var(--primary)';
    } else {
        input.type = "password";
        iconElement.classList.remove('fa-eye');
        iconElement.classList.add('fa-eye-slash');
        iconElement.style.color = 'var(--text-muted)';
    }
}

function toggleBotRealtime(isActive) {
    fetch('chat.php?ajax=toggle_bot', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({is_active: isActive?1:0}) })
    .then(r=>r.json()).then(d=>{ 
        if(d.success) showCustomAlert(isActive?"Bot Aktif":"Bot Dimatikan", "Status AI diperbarui.", "success"); 
        else { showCustomAlert("Gagal", d.message, "error"); document.getElementById('botToggle').checked = false; }
    }); 
}

async function saveProf(e) {
    e.preventDefault();
    const btn = document.getElementById('btnProf'); btn.innerText='Menyimpan...'; btn.disabled=true;
    const email = document.getElementById('accEmail').value; const currPass = document.getElementById('accCurrentPass').value;
    const newPass = document.getElementById('accNewPass').value; const confPass = document.getElementById('accConfirmPass').value;
    
    if(email !== AppConfig.currentEmail || newPass !== "") {
        if(!currPass) { btn.innerText='Simpan Perubahan'; btn.disabled=false; return showCustomAlert("Gagal", "Sandi saat ini wajib diisi jika Anda ingin merubah Data Akun!", "error"); }
        const accRes = await fetch('chat.php?ajax=update_account', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({ email, currentPass: currPass, newPass, confirmPass: confPass }) });
        const accData = await accRes.json();
        if(!accData.success) { btn.innerText='Simpan Perubahan'; btn.disabled=false; return showCustomAlert("Error", accData.message, "error"); }
    }
    
    const f = document.getElementById('profImg').files[0];
    let b64=''; if(f) b64 = await getBase64(f);
    fetch('chat.php?ajax=update_profile', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({ base64Image: b64 }) }).then(()=>{
        showCustomAlert("Berhasil", "Pengaturan Akun Berhasil Disimpan!", "success");
        setTimeout(() => location.reload(), 1500);
    });
}

let isBcRunning = false, bcAbort = false;

async function startBroadcast() {
    if (isBcRunning) return;
    const mode = document.getElementById('activeBcMode').value;
    const numbersStr = document.getElementById('bcNumbers').value;
    const delayStr = '10-30';
    const log = document.getElementById('bcLog');

    let text = '', imgFile = null, replyText = '', timeout = 0, replyDelayStr = '10-15', imgFileReply = null;

    if (mode === 'brutal') {
        text = document.getElementById('bcTextBrutal').value.trim();
        imgFile = document.getElementById('bcImageBrutal').files[0];
    } else {
        text = document.getElementById('bcTextRamah').value.trim();
        replyText = document.getElementById('bcReplyText').value.trim();
        timeout = parseInt(document.getElementById('bcTimeout').value) || 3600;
        replyDelayStr = document.getElementById('bcReplyDelay').value.trim() || '2-10';
        imgFileReply = document.getElementById('bcImageRamah').files[0];
    }

    if (!numbersStr || !text) return showCustomAlert("Peringatan", "Nomor dan Teks wajib diisi!", "error");
    const nums = numbersStr.split(/[\n,]+/).map(n => n.replace(/[^0-9]/g, '')).filter(n => n.length > 5);
    if (!nums.length) return showCustomAlert("Peringatan", "Tidak ada nomor valid!", "error");

    let base64Img = ''; if (imgFile) base64Img = await compressImage(imgFile);
    let base64ImgReply = ''; if (imgFileReply) base64ImgReply = await compressImage(imgFileReply);

    isBcRunning = true; bcAbort = false;
    const btn = document.getElementById('btnBc'); const btnStop = document.getElementById('btnBcStop');
    btn.style.display = 'none'; btnStop.style.display = 'block';
    document.getElementById('bcTabRow').style.opacity = '0.5'; document.getElementById('bcTabRow').style.pointerEvents = 'none';
    log.style.display = 'block'; log.innerHTML = '';

    for (let i = 0; i < nums.length; i++) {
        if (bcAbort) { log.innerHTML += `<div style="color:#f97316; font-weight:600;">⛔ Dihentikan.</div>`; break; }
        try {
            const res = await fetch('chat.php?ajax=send_broadcast_message', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify({ number: nums[i], text, image: base64Img }) });
            const d = await res.json();
            if (d.quota_exceeded) {
                log.innerHTML += `<div style="color:#ef4444; font-weight:600;">🚫 Quota broadcast habis! <a href="pricing.php" style="color:#1877f2;">Upgrade paket</a> untuk melanjutkan.</div>`;
                log.scrollTop = log.scrollHeight; break;
            }
            log.innerHTML += `<div style="color:${d.success?'#38bdf8':'#ef4444'}">${d.success?'✅':'❌'} ${nums[i]} - ${d.success?'Terkirim':d.message}</div>`; log.scrollTop = log.scrollHeight;

            if (mode === 'ramah' && d.success && replyText) {
                log.innerHTML += `<div style="color:#cbd5e1; font-style:italic;">⏳ Menunggu balasan (${timeout}dtk)...</div>`; log.scrollTop = log.scrollHeight;
                const waitRes = await fetch('chat.php?ajax=wait_reply', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify({ number: nums[i], timeoutSec: timeout }) });
                const wd = await waitRes.json();
                if (wd.replied) {
                    const rd = getDelayMs(replyDelayStr, 5000, 15000);
                    log.innerHTML += `<div style="color:#86efac;">💬 Dibalas! Jeda ${(rd/1000).toFixed(1)}dtk lalu kirim pesan kedua...</div>`; log.scrollTop = log.scrollHeight;
                    await new Promise(r => setTimeout(r, rd));
                    const r2 = await fetch('chat.php?ajax=send_broadcast_message', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify({ number: nums[i], text: replyText, image: base64ImgReply }) });
                    const d2 = await r2.json();
                    log.innerHTML += `<div style="color:${d2.success?'#38bdf8':'#ef4444'}">${d2.success?'✅':'❌'} ${nums[i]} - Pesan kedua ${d2.success?'terkirim':d2.message}</div>`; log.scrollTop = log.scrollHeight;
                } else {
                    log.innerHTML += `<div style="color:#f59e0b;">⏰ Tidak dibalas, lanjut ke nomor berikutnya.</div>`; log.scrollTop = log.scrollHeight;
                }
            }
        } catch(e) {}

        if (i < nums.length - 1 && !bcAbort) {
            const waitTime = getDelayMs(delayStr, 3000, 8000);
            log.innerHTML += `<div style="color:#f59e0b; font-style:italic;">⏳ Jeda ${(waitTime/1000).toFixed(1)} dtk...</div>`; log.scrollTop = log.scrollHeight;
            await new Promise(r => setTimeout(r, waitTime));
        }
    }

    if (!bcAbort) log.innerHTML += `<div style="color:#a78bfa; font-weight:600; margin-top:5px;">🏁 Broadcast Selesai!</div>`;
    log.scrollTop = log.scrollHeight;
    isBcRunning = false;
    btn.style.display = 'block'; btnStop.style.display = 'none';
    document.getElementById('bcTabRow').style.opacity = '1'; document.getElementById('bcTabRow').style.pointerEvents = 'auto';
}

function stopBroadcast() { bcAbort = true; }

async function startRand() {
    const mode = document.getElementById('activeRandMode').value;
    const prefix = document.getElementById('randPrefix').value.trim();
    const count = document.getElementById('randCount').value;
    const delay = document.getElementById('randDelay').value;
    
    let text = "", replyText = "", timeout = 0, replyDelayStr = "10-15", imgFile = null;
    
    if (mode === 'brutal') {
        text = document.getElementById('randTextBrutal').value.trim();
        imgFile = document.getElementById('randImageBrutal').files[0];
    } else {
        text = document.getElementById('randTextRamah').value.trim();
        replyText = document.getElementById('randReplyText').value.trim();
        timeout = document.getElementById('randTimeout')?.value ?? 3600;
        replyDelayStr = document.getElementById('randReplyDelay')?.value?.trim() || "2-10";
        imgFile = document.getElementById('randImageRamah').files[0];
    }

    if (!prefix || !text || !count) return showCustomAlert("Peringatan", "Form bertanda wajib belum diisi!", "error");
    
    let base64 = ""; if (imgFile) base64 = await getBase64(imgFile);
    const btn = document.getElementById('btnRand'); btn.innerText = "Memproses..."; btn.disabled = true;

    fetch('chat.php?ajax=bg_randomizer_start', { 
        method:'POST', headers:{'Content-Type':'application/json'}, 
        body: JSON.stringify({ mode, prefix, targetSuccessCount: count, text, image: base64, delayStr: delay, replyText, timeoutSec: timeout, replyDelayStr: replyDelayStr }) 
    }).then(() => { updateRandStatus(); });
}

async function stopRand() { fetch('chat.php?ajax=bg_randomizer_stop').then(() => updateRandStatus()); }

// FUNGSI INI AKAN KITA PANGGIL LANGSUNG SAAT HALAMAN DIMUAT (TANPA JEDA)
async function updateRandStatus() {
    try {
        const res = await fetch('chat.php?ajax=bg_randomizer_status'); 
        const d = await res.json(); 
        const log = document.getElementById('randLog');
        const btnS = document.getElementById('btnRand');
        const btnH = document.getElementById('btnRandStop');
        const tabRow = document.getElementById('randTabRow');

        if (d.isActive) {
            isRandRunning = true;
            btnS.style.display = 'none'; btnH.style.display = 'block';
            if(tabRow) { tabRow.style.opacity = "0.5"; tabRow.style.pointerEvents = "none"; }
            log.style.display = 'block'; 
            log.innerHTML = d.data.logs.map(l => `<div style="color:${l.type==='success'?'#38bdf8':(l.type==='error'?'#ef4444':(l.type==='finish'?'#a78bfa':'#cbd5e1'))}; ${l.type==='finish'?'font-weight:600;':''}">${l.text}</div>`).join("");
            log.scrollTop = log.scrollHeight;
        } else {
            isRandRunning = false;
            btnS.style.display = 'block'; btnS.disabled = false; btnS.innerText = "Mulai Eksekusi";
            btnH.style.display = 'none';
            if(tabRow) { tabRow.style.opacity = "1"; tabRow.style.pointerEvents = "auto"; }
            if(d.data && d.data.logs.length > 0) {
                log.style.display = 'block';
                log.innerHTML = d.data.logs.map(l => `<div style="color:${l.type==='success'?'#38bdf8':(l.type==='error'?'#ef4444':(l.type==='finish'?'#a78bfa':'#cbd5e1'))}; ${l.type==='finish'?'font-weight:600;':''}">${l.text}</div>`).join("");
                log.scrollTop = log.scrollHeight;
                // Tampilkan tombol lihat kontak jika ada nomor sukses
                const hasSuccess = d.data.logs.some(l => l.type === 'success');
                const btnKontak = document.getElementById('btnGoToKontak');
                if (btnKontak) btnKontak.style.display = hasSuccess ? 'block' : 'none';
            }
        }
    } catch(e) {}
}

async function updateBotLogs() {
    try {
        const res = await fetch('chat.php?ajax=bot_logs');
        const d = await res.json();
        const container = document.getElementById('botLogsContainer');
        if(container && d.logs && d.logs.length > 0) {
            let hasError = false;
            container.innerHTML = d.logs.map(l => {
                let clr = l.type === 'error' ? '#ef4444' : (l.type === 'success' ? '#38bdf8' : '#cbd5e1');
                if (l.type === 'error') hasError = true;
                return `<div style="color:${clr}; margin-bottom:4px;">[${l.time}] ${l.text}</div>`;
            }).join('');
            if (hasError) {
                container.innerHTML += `<div style="margin-top:10px; padding:8px 12px; background:rgba(239,68,68,0.15); border-radius:8px; color:#ef4444;">⚠️ Terjadi error. <a href="javascript:void(0)" onclick="switchPage('internal_chat')" style="color:#38bdf8; font-weight:700; text-decoration:underline;">Chat Admin</a> untuk bantuan.</div>`;
            }
            container.scrollTop = container.scrollHeight;
        }
    } catch(e){}
}

let pendingImageAttach = "";

async function previewAttachment(input) {
    if (input.files && input.files[0]) {
        pendingImageAttach = await getBase64(input.files[0]);
        document.getElementById('attachPreviewWrap').style.display = 'flex';
        document.getElementById('attachPreviewImg').src = pendingImageAttach;
        document.getElementById('msgInput').focus();
    }
}

function removeAttachment() {
    pendingImageAttach = "";
    document.getElementById('msgImageAttach').value = "";
    document.getElementById('attachPreviewWrap').style.display = 'none';
}

function sendMessage() { 
    if (!isWaConnected) return showCustomAlert("Akses Ditolak", "Anda harus menautkan WhatsApp terlebih dahulu!", "error");
    
    const i = document.getElementById('msgInput'); 
    const t = i.value.trim(); 
    
    if(!t && !pendingImageAttach) return; 
    if(!AppConfig.activeJid) return; 
    
    const btn = document.querySelector('.btn-send-main');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';

    fetch('chat.php?ajax=send_message', { 
        method:'POST', 
        headers:{'Content-Type':'application/json'}, 
        body:JSON.stringify({ 
            jid: AppConfig.activeJid, 
            text: t,
            image: pendingImageAttach 
        }) 
    })
    .then(r => r.json())
    .then(d => { 
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-paper-plane"></i>';
        
        if (d.success) {
            i.value = ""; 
            removeAttachment(); 
            fetchMsgs(); 
        } else {
            showCustomAlert("Gagal Mengirim", d.message || "Terjadi kesalahan di server.", "error");
        }
    })
    .catch(e => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-paper-plane"></i>';
        showCustomAlert("Error PHP", "Gagal menyambung ke database/backend.", "error");
    }); 
}

function fetchMsgs() { 
    if(AppConfig.activeJid) {
        fetch(`chat.php?ajax=messages&jid=${AppConfig.activeJid}`).then(r=>r.text()).then(h=>{ 
            const c=document.getElementById('messageContainer'); 
            if(c) { const isAtBottom = c.scrollHeight - c.scrollTop <= c.clientHeight + 100; c.innerHTML=h; if(isAtBottom) c.scrollTop=c.scrollHeight; } 
        }); 
    }
}

function fetchSide() { 
    const u = AppConfig.currentUser;
    let url = 'chat.php?ajax=sidebar';
    if (AppConfig.activeJid) {
        url += '&active_jid=' + encodeURIComponent(AppConfig.activeJid);
    }
    
    fetch(url).then(r=>r.json()).then(d=>{ 
        localStorage.setItem('wa_cache_sidebar_saved_' + u, d.html_saved);
        localStorage.setItem('wa_cache_sidebar_unsaved_' + u, d.html_unsaved);
        
        document.getElementById('listSaved').innerHTML = d.html_saved || '<div class="chat-list-empty"><i class="fa-regular fa-comment-dots"></i><p>Belum ada percakapan</p></div>'; 
        document.getElementById('listUnsaved').innerHTML = d.html_unsaved || '<div class="chat-list-empty"><i class="fa-regular fa-bell"></i><p>Tidak ada pesan baru</p></div>'; 
        
        const bS = document.getElementById('badgeSaved'); 
        if(d.unread_saved > 0) { bS.style.display = 'inline-block'; } else bS.style.display = 'none'; 
        
        const bU = document.getElementById('badgeUnsaved'); 
        if(d.unread_unsaved > 0) { bU.style.display = 'inline-block'; } else bU.style.display = 'none'; 
        
        const bT = document.getElementById('badgeTotalUnread');
        const totalU = parseInt(d.unread_saved) + parseInt(d.unread_unsaved);
        if(totalU > 0) { bT.style.display = 'block'; bT.innerText = totalU + ' Baru'; } else { bT.style.display = 'none'; }
    }); 
}

function toggleChatMenu() {
    const menu = document.getElementById('chatDropdownMenu');
    if (menu.style.display === 'none' || menu.style.display === '') {
        menu.style.display = 'flex';
    } else {
        menu.style.display = 'none';
    }
}

document.addEventListener('click', function(event) {
    const menu = document.getElementById('chatDropdownMenu');
    const trigger = document.querySelector('.fa-ellipsis-vertical');
    if (menu && menu.style.display === 'flex') {
        if (!menu.contains(event.target) && event.target !== trigger) {
            menu.style.display = 'none';
        }
    }
});

function openContactProfile() {
    document.getElementById('contactProfileModal').style.display = 'flex';
}

function deleteActiveContact() {
    showCustomConfirm("Hapus Kontak?", "Apakah Anda yakin ingin menghapus kontak ini dari database?", "danger", function() {
        document.getElementById('deleteContactJid').value = AppConfig.activeJid;
        document.getElementById('formDeleteContact').submit();
    });
}

function openChatAsync(e, el) {
    e.preventDefault(); 
    if (!isWaConnected) return showCustomAlert("Akses Ditolak", "Anda harus menautkan WhatsApp terlebih dahulu!", "error");

    switchPage('chat', 'system');

    const jid = el.getAttribute('data-jid'); 
    window.history.pushState({jid}, "", "?jid=" + jid);
    
    AppConfig.activeJid = jid; 
    AppConfig.headerName = el.getAttribute('data-name'); 
    AppConfig.currentRealNumber = el.getAttribute('data-realnum'); 
    AppConfig.formattedJid = jid.replace(/(@s\.whatsapp\.net|@lid|@g\.us)/g, '').split(':')[0];
    const isS = el.getAttribute('data-saved') === '1';
    
    const color = el.getAttribute('data-color');
    const avatarUrl = el.getAttribute('data-avatar');

    document.getElementById('chatEmptyState').style.display = 'none'; 
    const chatBox = document.getElementById('chatBoxState');
    chatBox.style.display = 'flex'; chatBox.style.flexDirection = 'column'; chatBox.style.height = '100%';
    
    document.getElementById('chatHeaderAvatar').style.backgroundColor = color; 
    document.getElementById('chatHeaderAvatar').style.backgroundImage = `url('${avatarUrl}')`; 
    document.getElementById('chatHeaderAvatar').style.backgroundSize = "cover"; 
    document.getElementById('chatHeaderAvatar').innerText = ''; 
    
    document.getElementById('chatHeaderName').innerText = AppConfig.headerName; 
    
    document.getElementById('profileModalAvatar').style.backgroundColor = color;
    document.getElementById('profileModalAvatar').style.backgroundImage = `url('${avatarUrl}')`;
    document.getElementById('profileModalAvatar').style.backgroundSize = "cover";
    document.getElementById('profileModalAvatar').innerText = '';
    
    document.getElementById('profileModalName').innerText = AppConfig.headerName;
    document.getElementById('profileModalJid').innerText = AppConfig.formattedJid;
    document.getElementById('profileModalLid').innerText = jid;
    
    if(isS) {
        document.getElementById('profileModalRealNumBox').style.display = 'flex';
        document.getElementById('profileModalRealNum').innerText = AppConfig.currentRealNumber;
        document.getElementById('btnMenuSave').style.display = 'none';
        document.getElementById('btnMenuEdit').style.display = 'flex';
    } else {
        document.getElementById('profileModalRealNumBox').style.display = 'none';
        document.getElementById('btnMenuSave').style.display = 'flex';
        document.getElementById('btnMenuEdit').style.display = 'none';
    }

    document.querySelectorAll('.chat-item').forEach(i => i.classList.remove('active')); 
    el.classList.add('active');
    
    if (window.innerWidth <= 768) { 
        document.getElementById('inboxListPanel').classList.add('mobile-hidden');
        document.getElementById('mainContentArea').classList.remove('mobile-hidden');
        document.getElementById('mainContentArea').classList.add('active-mobile');
    }
    
    document.getElementById('messageContainer').innerHTML = '<div style="text-align:center; margin-top:20px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat...</div>';
    fetchMsgs(); fetchSide(); return false;
}

function closeActiveChat(event) { 
    if(event) event.stopPropagation(); 
    if (window.innerWidth <= 768) {
        document.getElementById('inboxListPanel').classList.remove('mobile-hidden');
        document.getElementById('mainContentArea').classList.add('mobile-hidden');
        document.getElementById('mainContentArea').classList.remove('active-mobile');
    }
    document.getElementById('chatBoxState').style.display = 'none';
    document.getElementById('chatEmptyState').style.display = 'flex';
    window.history.pushState({}, "", "chat.php"); 
    AppConfig.activeJid = null; 
    document.querySelectorAll('.chat-item').forEach(item => item.classList.remove('active')); 
}

document.addEventListener('keydown', function(event) {
    if (event.key === "Escape" && AppConfig.activeJid) {
        closeActiveChat();
    }
});

window.addEventListener('popstate', function(event) { 
    if (window.innerWidth <= 768) { closeActiveChat(); } 
    else { window.location.href = 'chat.php'; } 
});

function resetWA() { 
    showCustomConfirm("Reset WhatsApp?", "Semua sesi WA akan diputus. Anda perlu menautkan ulang.", "danger", function() { 
        fetch('chat.php?ajax=reset_wa').then(r=>r.json()).then(d=>{ 
            if(d.success) { 
                isWaConnected = false; 
                localStorage.removeItem('wa_cache_profile_pic_' + AppConfig.currentUser);
                updateWaUI(); 
                showCustomAlert("Berhasil", "WhatsApp telah di-reset.", "success"); 
            } 
        }); 
    }); 
}

function logoutWeb() { 
    showCustomConfirm("Keluar Akun?", "Anda akan keluar dari dashboard.", "warning", function() { 
        const u = AppConfig.currentUser;
        Object.keys(localStorage).filter(k => k.includes('_' + u)).forEach(k => localStorage.removeItem(k));
        window.location.href='chat.php?action=logout'; 
    }); 
}

function openModal(mode) {
    const modal = document.getElementById('contactModal'); document.getElementById('contactModalOldJid').value = AppConfig.activeJid; document.getElementById('contactModalJid').value = AppConfig.activeJid;
    if(mode === 'add') { document.getElementById('modalTitle').innerHTML = '<i class="fa-solid fa-user-plus" style="color:var(--primary);"></i> Simpan Kontak'; document.getElementById('modalAction').value = 'save_contact'; document.getElementById('field_name').value = ''; document.getElementById('field_number').value = AppConfig.formattedJid; } 
    else { document.getElementById('modalTitle').innerHTML = '<i class="fa-solid fa-user-pen" style="color:var(--primary);"></i> Edit Kontak'; document.getElementById('modalAction').value = 'update_contact'; document.getElementById('field_name').value = AppConfig.headerName; document.getElementById('field_number').value = AppConfig.currentRealNumber; }
    modal.style.display = 'flex';
}

function editContactFromBook(jid, name, realNumber) {
    const modal = document.getElementById('contactModal');
    document.getElementById('modalTitle').innerHTML = '<i class="fa-solid fa-user-pen" style="color:var(--primary);"></i> Edit Kontak'; document.getElementById('modalAction').value = 'update_contact'; document.getElementById('contactModalOldJid').value = jid; document.getElementById('contactModalJid').value = jid; document.getElementById('field_name').value = name; document.getElementById('field_number').value = realNumber;
    modal.style.display = 'flex';
}

let isWaConnected = typeof AppConfig !== 'undefined' && AppConfig.isWaLinked ? true : false;
let _waReconnectPending = false;
let _waReconnectTimer = null;
let _waCheckInProgress = false;

function checkWaConnection() {
    if (_waCheckInProgress) return;
    _waCheckInProgress = true;
    fetch('chat.php?ajax=check_status')
    .then(r => r.json())
    .then(d => {
        _waCheckInProgress = false;
        const wasConnected = isWaConnected;
        isWaConnected = d.connected;
        updateWaUI();
        if (isWaConnected) {
            // Berhasil terhubung — bersihkan semua pending state
            _waReconnectPending = false;
            if (_waReconnectTimer) { clearTimeout(_waReconnectTimer); _waReconnectTimer = null; }
        } else {
            // Terputus — trigger reconnect jika belum ada yang berjalan
            if (!_waReconnectPending) {
                _waReconnectPending = true;
                fetch('chat.php?ajax=reconnect_wa', { method: 'POST' })
                    .then(r => r.json())
                    .catch(() => {});
            }
            // Selalu reset pending setelah 12 detik agar retry terus berjalan
            if (_waReconnectTimer) clearTimeout(_waReconnectTimer);
            _waReconnectTimer = setTimeout(() => {
                _waReconnectPending = false;
                _waReconnectTimer = null;
            }, 12000);
        }
    }).catch(() => { _waCheckInProgress = false; });
}

// Cek ulang segera saat tab kembali aktif (user buka kembali tab yang lama idle)
document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
        _waReconnectPending = false;
        if (_waReconnectTimer) { clearTimeout(_waReconnectTimer); _waReconnectTimer = null; }
        checkWaConnection();
    }
});

function updateWaUI() {
    const icons = document.querySelectorAll('.wa-status-icon');
    const texts = document.querySelectorAll('.wa-status-text');
    
    if (isWaConnected) {
        icons.forEach(i => { i.className = 'fa-solid fa-link wa-status-icon'; i.style.color = '#22c55e'; });
        texts.forEach(t => { t.innerText = 'Terhubung'; t.style.color = '#22c55e'; t.style.fontWeight = '600'; });
        document.getElementById('pairingModal').style.display = 'none';
    } else {
        icons.forEach(i => { i.className = 'fa-solid fa-link-slash wa-status-icon'; i.style.color = 'var(--danger)'; });
        texts.forEach(t => { t.innerText = 'Terputus'; t.style.color = 'var(--danger)'; t.style.fontWeight = '600'; });
    }
}

function handleWaAction() {
    if (isWaConnected) {
        resetWA();
    } else {
        document.getElementById('pairingModal').style.display = 'flex';
        document.getElementById('pairingStep1').style.display = 'block';
        document.getElementById('pairingStep2').style.display = 'none';
    }
}

function handleTgAction() {
    const modal = document.getElementById('tgPairingModal');
    if (modal) modal.style.display = 'flex';
}

function requestPairingCode() {
    const phone = document.getElementById('pairingPhoneInput').value.trim();
    if(!phone) return showCustomAlert("Peringatan", "Nomor WA tidak boleh kosong!", "error");
    
    const btn = document.getElementById('btnGetPairing');
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Memproses...';
    btn.disabled = true;

    fetch('chat.php?ajax=get_pairing_code', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({phone: phone})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success && d.code) {
            btn.innerHTML = 'Dapatkan Kode Pairing';
            btn.disabled = false;
            document.getElementById('pairingStep1').style.display = 'none';
            document.getElementById('pairingStep2').style.display = 'block';
            document.getElementById('pairingCodeDisplay').innerText = d.code;
        } 
        else if (d.message === "ALREADY_CONNECTED" || (d.message && d.message.includes("ALREADY"))) {
            fetch('chat.php?ajax=check_status')
            .then(r => r.json())
            .then(statusData => {
                if (statusData.connected) {
                    btn.innerHTML = 'Dapatkan Kode Pairing';
                    btn.disabled = false;
                    isWaConnected = true;
                    updateWaUI();
                    showCustomAlert("Berhasil", "WhatsApp Anda sudah terhubung!", "success");
                } else {
                    btn.innerHTML = '<i class="fa-solid fa-broom"></i> Memperbaiki Error...';
                    fetch('chat.php?ajax=reset_wa').then(() => {
                        setTimeout(() => { requestPairingCode(); }, 1500);
                    });
                }
            });
        } 
        else {
            btn.innerHTML = 'Dapatkan Kode Pairing';
            btn.disabled = false;
            showCustomAlert("Gagal", d.message || "Gagal mendapatkan kode dari server.", "error");
        }
    })
    .catch(e => {
        btn.innerHTML = 'Dapatkan Kode Pairing';
        btn.disabled = false;
        showCustomAlert("Error", "Gagal menyambung ke server Node.js. Silakan coba lagi.", "error");
    });
}

document.addEventListener("DOMContentLoaded", () => { 
    
    const u = AppConfig.currentUser;

    // Hard reload jika versi app berubah (ada update kode)
    const APP_VER_KEY = 'wa_app_version';
    const storedVer = localStorage.getItem(APP_VER_KEY);
    if (storedVer && storedVer !== AppConfig.appVersion) {
        localStorage.clear();
        localStorage.setItem(APP_VER_KEY, AppConfig.appVersion);
        window.location.reload(true);
        return;
    }
    localStorage.setItem(APP_VER_KEY, AppConfig.appVersion);

    let lastPage = localStorage.getItem('wa_active_page_' + u) || 'chat';
    if (lastPage === 'pricing') lastPage = 'chat';
    switchPage(lastPage, 'system'); 

    initFormCache();
    const savedRandMode = localStorage.getItem('wa_leads_mode_' + u) || 'brutal';
    switchRandTab(savedRandMode);
    const savedBcMode = localStorage.getItem('wa_bc_mode_' + u) || 'brutal';
    switchBcTab(savedBcMode);

    const cachedSaved = localStorage.getItem('wa_cache_sidebar_saved_' + u);
    const cachedUnsaved = localStorage.getItem('wa_cache_sidebar_unsaved_' + u);
    if (cachedSaved) document.getElementById('listSaved').innerHTML = cachedSaved;
    if (cachedUnsaved) document.getElementById('listUnsaved').innerHTML = cachedUnsaved;

    const fallbackMyAvatar = `https://api.dicebear.com/9.x/avataaars/svg?seed=${encodeURIComponent(u)}`;
    const cachedPic = localStorage.getItem('wa_cache_profile_pic_' + u) || fallbackMyAvatar;
    
    document.getElementById('myProfilePic').innerHTML = ""; 
    document.getElementById('myProfilePic').style.backgroundImage = `url('${cachedPic}')`; 
    document.getElementById('myProfilePic').style.backgroundSize = "cover";
    
    document.getElementById('myProfilePicMenu').innerHTML = ""; 
    document.getElementById('myProfilePicMenu').style.backgroundImage = `url('${cachedPic}')`; 
    document.getElementById('myProfilePicMenu').style.backgroundSize = "cover";

    fetch('chat.php?ajax=get_my_pic').then(r=>r.json()).then(d=>{ 
        if(d.success && d.url && d.url !== cachedPic) { 
            localStorage.setItem('wa_cache_profile_pic_' + u, d.url); 
            document.getElementById('myProfilePic').style.backgroundImage = `url('${d.url}')`; 
            document.getElementById('myProfilePicMenu').style.backgroundImage = `url('${d.url}')`; 
        }
    }).catch(e=>{});
    
    switchTab(localStorage.getItem('wa_spacer_active_tab_' + u) || 'saved');
    fetchSide(); 
    
    let touchstartX = 0;
    let touchendX = 0;
    const inboxArea = document.getElementById('inboxListPanel');
    if(inboxArea) {
        inboxArea.addEventListener('touchstart', e => { touchstartX = e.changedTouches[0].screenX; }, {passive: true});
        inboxArea.addEventListener('touchend', e => { 
            touchendX = e.changedTouches[0].screenX; 
            if (touchendX < touchstartX - 60) switchTab('unsaved');
            if (touchendX > touchstartX + 60) switchTab('saved');
        }, {passive: true});
    }

    // ========================================================
    // FIX BUG UI RESET: CEK STATUS INSTAN SAAT HALAMAN DIMUAT
    // ========================================================
    updateRandStatus(); // Cek langsung di detik 0!
    
    setInterval(updateRandStatus, 2000); // Lanjut cek berkala tiap 2 detik
    setInterval(() => { fetchMsgs(); fetchSide(); updateBotLogs(); }, 3000);
    
    checkWaConnection();
    setInterval(checkWaConnection, 3000); 

    if (window.innerWidth <= 768 && AppConfig.activeJid && lastPage === 'chat') {
        document.getElementById('inboxListPanel').classList.add('mobile-hidden');
        document.getElementById('mainContentArea').classList.remove('mobile-hidden');
        document.getElementById('mainContentArea').classList.add('active-mobile');
    }
});

// Custom file input: update label text on file select
['randImageBrutal','randImageRamah','bcImageBrutal','bcImageRamah'].forEach(function(id) {
  var el = document.getElementById(id);
  if (!el) return;
  el.addEventListener('change', function() {
    var txt = document.getElementById(id + '-text');
    if (txt) txt.textContent = this.files && this.files.length > 0 ? this.files[0].name : 'Tidak ada file';
  });
});


// =============================================
// TEMPLATE PESAN
// =============================================
async function saveTemplate() {
    const name    = document.getElementById('tplName').value.trim();
    const message = document.getElementById('tplMessage').value.trim();
    if (!name || !message) return showToast('Nama dan isi template wajib diisi.', 'error');

    const btn = event.target;
    btn.disabled = true; btn.textContent = 'Menyimpan...';
    const res = await fetch('controller.php?ajax=save_template', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ name, message })
    });
    const data = await res.json();
    btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-floppy-disk"></i> Simpan Template';

    if (data.success) {
        showToast('Template disimpan!', 'success');
        document.getElementById('tplName').value = '';
        document.getElementById('tplMessage').value = '';
        loadTemplates();
    } else {
        showToast(data.message || 'Gagal menyimpan.', 'error');
    }
}

async function loadTemplates() {
    const container = document.getElementById('templateList');
    if (!container) return;
    container.innerHTML = '<div style="color:var(--text-muted);font-size:13px;">Memuat...</div>';

    const res = await fetch('controller.php?ajax=get_templates');
    const list = await res.json();

    if (!list.length) {
        container.innerHTML = '<div style="color:var(--text-muted);font-size:13px;">Belum ada template.</div>';
        return;
    }

    container.innerHTML = list.map(t => `
        <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-md);padding:12px 16px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:6px;">
                <span style="font-weight:600;font-size:14px;">${t.name}</span>
                <div style="display:flex;gap:8px;align-items:center;">
                    <select id="tplTarget_${t.id}" style="font-size:12px;padding:4px 8px;border:1px solid var(--border);border-radius:6px;background:var(--surface);color:var(--text-main);">
                        <option value="brutal">Brutal</option>
                        <option value="ramah">Ramah</option>
                        <option value="jadwal">Jadwal</option>
                    </select>
                    <button onclick="useTemplate(${JSON.stringify(t.message)}, document.getElementById('tplTarget_${t.id}').value)" style="background:var(--primary);color:white;border:none;border-radius:6px;padding:5px 12px;cursor:pointer;font-size:12px;"><i class="fa-solid fa-arrow-up-right-from-square"></i> Pakai</button>
                    <button onclick="deleteTemplate(${t.id})" style="background:none;border:1px solid #ef4444;color:#ef4444;border-radius:6px;padding:5px 10px;cursor:pointer;font-size:12px;"><i class="fa-solid fa-trash"></i></button>
                </div>
            </div>
            <div style="font-size:12px;color:var(--text-muted);white-space:pre-wrap;">${t.message.substring(0, 120)}${t.message.length > 120 ? '...' : ''}</div>
        </div>
    `).join('');
}

function useTemplate(message, target) {
    const targetMap = {
        brutal: { tab: 'brutal', el: 'bcTextBrutal' },
        ramah:  { tab: 'ramah',  el: 'bcTextRamah' },
        jadwal: { tab: 'jadwal', el: 'schedMessage' },
    };
    const t = targetMap[target] || targetMap.brutal;
    switchBcTab(t.tab);
    const el = document.getElementById(t.el);
    if (el) { el.value = message; el.dispatchEvent(new Event('input')); }
    showToast('Template diterapkan.', 'success');
}

async function deleteTemplate(id) {
    if (!confirm('Hapus template ini?')) return;
    await fetch('controller.php?ajax=delete_template', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id })
    });
    loadTemplates();
}

// =============================================
// =============================================
// LAPORAN & STATISTIK
// =============================================
let statsChart = null;

async function loadStats() {
    const res = await fetch('controller.php?ajax=get_stats');
    const d = await res.json();

    document.getElementById('stat_total_msg').textContent    = d.total_msg.toLocaleString('id');
    document.getElementById('stat_sent').textContent         = d.sent_msg.toLocaleString('id');
    document.getElementById('stat_received').textContent     = d.recv_msg.toLocaleString('id');
    document.getElementById('stat_contacts').textContent     = d.contacts.toLocaleString('id');
    document.getElementById('stat_broadcast_done').textContent = d.bc_done.toLocaleString('id');
    document.getElementById('stat_quota_left').textContent   = typeof d.quota_left === 'number' ? d.quota_left.toLocaleString('id') : d.quota_left;

    // Grafik
    const ctx = document.getElementById('chartMessages').getContext('2d');
    if (statsChart) statsChart.destroy();
    statsChart = new Chart(ctx, {
        type: 'bar',
        data: {
            labels: d.chart_labels,
            datasets: [
                { label: 'Terkirim', data: d.chart_sent, backgroundColor: '#1877f2', borderRadius: 4 },
                { label: 'Masuk',    data: d.chart_recv, backgroundColor: '#8b5cf6', borderRadius: 4 },
            ]
        },
        options: {
            responsive: true,
            plugins: { legend: { position: 'top' } },
            scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
        }
    });

    // Tabel riwayat broadcast
    const statusColor = { pending:'#f59e0b', processing:'#1877f2', done:'#10b981', failed:'#ef4444' };
    const statusLabel = { pending:'Menunggu', processing:'Berjalan', done:'Selesai', failed:'Gagal' };
    const hist = document.getElementById('broadcastHistory');
    if (!d.bc_history.length) {
        hist.innerHTML = '<div style="color:var(--text-muted);font-size:13px;">Belum ada riwayat broadcast.</div>';
        return;
    }
    hist.innerHTML = `<table style="width:100%;border-collapse:collapse;font-size:13px;">
        <thead><tr style="border-bottom:2px solid var(--border);">
            <th style="text-align:left;padding:8px 10px;">Nama</th>
            <th style="text-align:left;padding:8px 10px;">Waktu</th>
            <th style="text-align:center;padding:8px 10px;">Status</th>
            <th style="text-align:center;padding:8px 10px;">Terkirim</th>
        </tr></thead>
        <tbody>${d.bc_history.map(r => `
            <tr style="border-bottom:1px solid var(--border);">
                <td style="padding:8px 10px;">${r.schedule_name || '-'}</td>
                <td style="padding:8px 10px;color:var(--text-muted);">${r.scheduled_at}</td>
                <td style="padding:8px 10px;text-align:center;"><span style="color:${statusColor[r.status]};font-weight:600;">${statusLabel[r.status]}</span></td>
                <td style="padding:8px 10px;text-align:center;">${r.sent}/${r.total}</td>
            </tr>`).join('')}
        </tbody></table>`;
}
