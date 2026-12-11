/* لانشر السيارة — المنطق الرئيسي */
(() => {
  const $ = id => document.getElementById(id);
  const DEFAULT_APPS = [
    { icon: '🗺️', name: 'خرائط جوجل', target: 'com.google.android.apps.maps', color: '#1e8e3e' },
    { icon: '🚙', name: 'Waze', target: 'com.waze', color: '#21a9d6' },
    { icon: '▶', name: 'يوتيوب', target: 'com.google.android.youtube', color: '#e62117' },
    { icon: '♫', name: 'سبوتيفاي', target: 'com.spotify.music', color: '#1db954' },
    { icon: '🎵', name: 'يوتيوب ميوزك', target: 'com.google.android.apps.youtube.music', color: '#c4302b' },
    { icon: '🎧', name: 'أنغامي', target: 'com.anghami', color: '#7b2ff7' },
    { icon: '💬', name: 'واتساب', target: 'com.whatsapp', color: '#128c7e' },
    { icon: '⚙', name: 'الإعدادات', target: 'com.android.settings', color: '#546e7a' },
  ];
  const DEF = {
    tank: 70, cons: 9.5, learn: true, lowRange: 60, limit: 120, beep: true, speedCal: 0,
    theme: 'auto', accent: 'teal', gaugeMax: 220, wake: true, demo: false, digits: 'arab', hijri: true, carColor: '#eef0ee', style: 'classic', voice: true, alertsOff: {}, apps: DEFAULT_APPS,
  };
  const load = (k, d) => { try { return { ...d, ...JSON.parse(localStorage.getItem(k) || '{}') }; } catch { return { ...d }; } };
  let S = load('settings', DEF);
  // كامري 2014 (صندوق Raise): المسافة المتبقية بالميل في الإطار 0x21
  S.canMap = S.canMap || {};
  if (!S.canMap.range) S.canMap.range = { k: '7:2033', i: 7, n: 2, le: false, scale: 1, mile: true };
  let T = load('trip', { dist: 0, drive: 0, max: 0, fuelL: S.tank * 0.5, sinceRefuel: 0 });
  const NATIVE = !!(window.Android && window.Android.isNative);
  const live = { speed: 0, src: 'GPS', obdSpeed: null, obdFuel: null, fuelUnsupported: false, coolant: null, rpm: null, heading: null, alt: null, gpsOk: false, lastFix: null, obdOn: false };
  const save = () => { localStorage.setItem('settings', JSON.stringify(S)); };
  const saveTrip = () => localStorage.setItem('trip', JSON.stringify(T));

  /* ---------- العداد ---------- */
  const CX = 150, CY = 150, R = 122, A0 = 135, SWEEP = 270;
  const pt = (deg, r = R) => { const a = deg * Math.PI / 180; return [CX + r * Math.cos(a), CY + r * Math.sin(a)]; };
  function arc(from, to, r = R) {
    if (to - from < 0.01) to = from + 0.01;
    const [x1, y1] = pt(from, r), [x2, y2] = pt(to, r);
    return `M${x1.toFixed(2)} ${y1.toFixed(2)} A${r} ${r} 0 ${to - from > 180 ? 1 : 0} 1 ${x2.toFixed(2)} ${y2.toFixed(2)}`;
  }
  function buildGauge() {
    const g = $('ticks'); g.innerHTML = '';
    const max = +S.gaugeMax, step = max > 200 ? 20 : 20;
    for (let v = 0; v <= max; v += step / 2) {
      const deg = A0 + SWEEP * v / max, major = v % step === 0;
      const [x1, y1] = pt(deg, R - 14), [x2, y2] = pt(deg, R - (major ? 26 : 20));
      g.insertAdjacentHTML('beforeend', `<line class="${major ? 'major' : ''}" x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}"/>`);
      if (major && (v % (step * 2) === 0 || max <= 180)) {
        const [tx, ty] = pt(deg, R - 45);
        g.insertAdjacentHTML('beforeend', `<text x="${tx}" y="${ty}">${v}</text>`);
      }
    }
    $('arcBg').setAttribute('d', arc(A0, A0 + SWEEP));
    const ld = A0 + SWEEP * Math.min(S.limit, max) / max;
    $('arcLimit').setAttribute('d', arc(ld - 1, ld + 1, R + 13));
    $('arcRed').setAttribute('d', arc(A0 + SWEEP * 0.8, A0 + SWEEP, R + 13));
    buildRose();
    $('limitView').textContent = S.limit;
  }
  function drawSpeed(v) {
    const max = +S.gaugeMax;
    $('arcVal').setAttribute('d', arc(A0, A0 + SWEEP * Math.min(v, max) / max));
    $('speed').textContent = Math.round(v);
    $('speed').classList.toggle('over', v > S.limit);
  }

  /* ---------- الوقت والتاريخ ---------- */
  function tick() {
    const d = new Date();
    const nu = S.digits === 'latn' ? 'latn' : 'arab';
    $('clock').textContent = d.toLocaleTimeString('ar-u-nu-' + nu, { hour: 'numeric', minute: '2-digit' });
    $('day').textContent = d.toLocaleDateString('ar', { weekday: 'long' });
    $('date').textContent = d.toLocaleDateString('ar-u-nu-' + nu, { day: 'numeric', month: 'long', year: 'numeric' });
    let hj = '';
    if (S.hijri) {
      try { hj = d.toLocaleDateString('ar-SA-u-ca-islamic-umalqura-nu-' + nu, { day: 'numeric', month: 'long', year: 'numeric' }); } catch (e) {}
      if (hj && !/هـ/.test(hj)) hj += ' هـ';
    }
    $('hijri').textContent = hj;
    $('car').style.setProperty('--paint', S.carColor);
    applyTheme(d);
  }
  function applyTheme(d = new Date()) {
    const h = d.getHours();
    const light = S.theme === 'light' || (S.theme === 'auto' && h >= 6 && h < 17);
    document.body.classList.toggle('light', light);
    document.body.className = document.body.className.replace(/accent-\w+/g, '').trim();
    if (S.accent !== 'teal') document.body.classList.add('accent-' + S.accent);
    setMapTheme(light);
    document.body.classList.toggle('sport', S.style === 'sport');
  }

  /* ---------- الوقود والمدى ---------- */
  function fuelPct() {
    if (live.obdFuel != null) return live.obdFuel;
    return Math.max(0, Math.min(100, T.fuelL / S.tank * 100));
  }
  function render() {
    const pct = fuelPct(), liters = pct / 100 * S.tank;
    const range = live.canRange != null ? live.canRange : liters / (S.cons / 100);
    const low = range <= S.lowRange;
    $('range').textContent = Math.round(range);
    $('range').parentElement.classList.toggle('low', low);
    $('fuelPct').textContent = Math.round(pct);
    $('fuelLiters').textContent = liters.toFixed(1) + ' لتر';
    $('fuelFill').style.width = pct + '%';
    $('fuelFill').classList.toggle('low', low);
    $('rangeNote').textContent = live.canRange != null ? 'من كمبيوتر السيارة (CAN)' + (live.odo ? ` • العداد ${Math.round(live.odo).toLocaleString('en')} كم` : '')
      : live.obdFuel != null ? 'مستوى الوقود من كمبيوتر السيارة (OBD)'
      : 'تقدير حسب المسافة المقطوعة ومعدل الاستهلاك';
    $('cons').textContent = (+S.cons).toFixed(1);
    $('trip').textContent = T.dist.toFixed(1);
    const m = Math.floor(T.drive / 60);
    $('tripTime').textContent = Math.floor(m / 60) + ':' + String(m % 60).padStart(2, '0');
    $('avg').textContent = T.drive > 30 ? Math.round(T.dist / (T.drive / 3600)) : 0;
    $('max').textContent = Math.round(T.max);
    $('coolant').textContent = live.coolant ?? '—';
    if (live.rpm != null) { $('rpmWrap').hidden = false; $('rpm').textContent = Math.round(live.rpm); }
    $('heading').textContent = live.heading == null ? '—' : dirName(live.heading);
    $('alt').textContent = live.alt == null ? '—' : Math.round(live.alt) + 'م';
    $('speedSrc').textContent = live.src;

    // التنبيهات
    const alerts = [];
    if (low) alerts.push(`⚠ الوقود منخفض — متبقي ${Math.round(range)} كم`);
    if (live.speed > S.limit) alerts.push(`تجاوزت حد السرعة ${S.limit}`);
    if (live.coolant != null && live.coolant >= 110) alerts.push('🌡 حرارة المحرك مرتفعة');
    activeCar.forEach(m => alerts.push('⚠ ' + m));
    $('alertBar').textContent = alerts.join('  ·  ');
    $('alertBar').classList.toggle('show', alerts.length > 0);
  }
  const DIRS = ['شمال', 'شمال شرق', 'شرق', 'جنوب شرق', 'جنوب', 'جنوب غرب', 'غرب', 'شمال غرب'];
  const dirName = h => DIRS[Math.round(((h % 360) + 360) % 360 / 45) % 8];

  // يُستدعى مع كل تحديث للسرعة والمسافة
  let lastBeep = 0;
  let brakeUntil = 0, lastSpd = 0, lastSpdT = Date.now();
  function onMotion(speedKmh, distKm, dtSec) {
    speedKmh = Math.max(0, speedKmh * (1 + S.speedCal / 100));
    const nowT = Date.now(), dts = (nowT - lastSpdT) / 1000;
    if (dts > 0.2) {
      // إضاءة الفرامل عند التباطؤ أكثر من 4 كم/س في الثانية أو عند التوقف
      if ((lastSpd - speedKmh) / dts > 4) brakeUntil = nowT + 1200;
      lastSpd = speedKmh; lastSpdT = nowT;
    }
    live.speed = speedKmh;
    if (distKm > 0) {
      T.dist += distKm; T.sinceRefuel += distKm;
      if (live.obdFuel == null) T.fuelL = Math.max(0, T.fuelL - distKm * S.cons / 100);
    }
    if (speedKmh > 3) T.drive += dtSec;
    T.max = Math.max(T.max, speedKmh);
    drawSpeed(speedKmh);
    if (S.beep && !S.voice && speedKmh > S.limit && Date.now() - lastBeep > 5000) { beep(); lastBeep = Date.now(); }
  }

  /* ---------- GPS ---------- */
  let prev = null;
  const hav = (a, b) => {
    const R = 6371, dLat = (b.lat - a.lat) * Math.PI / 180, dLon = (b.lon - a.lon) * Math.PI / 180;
    const x = Math.sin(dLat / 2) ** 2 + Math.cos(a.lat * Math.PI / 180) * Math.cos(b.lat * Math.PI / 180) * Math.sin(dLon / 2) ** 2;
    return 2 * R * Math.asin(Math.sqrt(x));
  };
  function startGPS() {
    if (!('geolocation' in navigator)) return;
    setChip('gpsChip', 'wait');
    navigator.geolocation.watchPosition(p => {
      const c = p.coords, now = p.timestamp;
      live.gpsOk = true; live.lastFix = Date.now(); setChip('gpsChip', 'on');
      if (c.heading != null && !isNaN(c.heading) && (c.speed || 0) > 1) live.heading = c.heading;
      if (c.altitude != null) live.alt = c.altitude;
      const cur = { lat: c.latitude, lon: c.longitude, t: now };
      live.lat = c.latitude; live.lon = c.longitude; updateMap();
      let dist = 0, dt = 0, spd = c.speed != null ? c.speed * 3.6 : null;
      if (prev) {
        dt = (now - prev.t) / 1000;
        const d = hav(prev, cur);
        if (c.accuracy < 35 && dt > 0 && d / (dt / 3600) < 260) {
          dist = d;
          if (spd == null) spd = d / (dt / 3600);
        }
      }
      if (c.accuracy < 35 || !prev) prev = cur;
      if (S.demo) return;
      if (live.obdOn && live.obdSpeed != null) return; // OBD هو مصدر السرعة والمسافة
      live.src = 'GPS'; onMotion(spd || 0, dist, dt);
    }, () => setChip('gpsChip', 'off'), { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 });
    setInterval(() => { if (live.lastFix && Date.now() - live.lastFix > 10000) setChip('gpsChip', 'wait'); }, 5000);
  }
  const setChip = (id, st) => { $(id).classList.remove('on', 'wait'); if (st !== 'off') $(id).classList.add(st); };

  /* ---------- OBD ---------- */
  const log = m => { const el = $('obdLog'); el.textContent = (el.textContent === 'غير متصل' ? '' : el.textContent + '\n') + m; el.scrollTop = 1e9; };
  OBD.onLog = log;
  OBD.onState = st => { live.obdOn = st === 'on'; setChip('obdChip', st); if (st !== 'on') { live.obdSpeed = null; live.obdFuel = null; } };
  let lastObd = Date.now();
  OBD.onData = d => {
    if (d.speed != null) {
      const now = Date.now(), dt = (now - lastObd) / 1000; lastObd = now;
      live.obdSpeed = d.speed; live.src = 'OBD';
      if (!S.demo) onMotion(d.speed, d.speed * Math.min(dt, 3) / 3600, Math.min(dt, 3)); // المسافة من سرعة العجلات
    }
    if (d.fuel != null) {
      if (S.learn && live.obdFuel != null) learnFromObd(d.fuel);
      live.obdFuel = d.fuel; T.fuelL = d.fuel / 100 * S.tank;
    }
    if (d.fuelUnsupported) live.fuelUnsupported = true;
    if (d.coolant != null) live.coolant = d.coolant;
    if (d.rpm != null) live.rpm = d.rpm;
  };
  // تعلّم الاستهلاك من انخفاض نسبة الوقود الحقيقية
  let learnRef = null;
  function learnFromObd(fuel) {
    if (!learnRef) { learnRef = { fuel, dist: T.dist }; return; }
    const used = (learnRef.fuel - fuel) / 100 * S.tank, km = T.dist - learnRef.dist;
    if (fuel > learnRef.fuel + 5) { learnRef = { fuel, dist: T.dist }; return; } // تعبئة
    if (km > 40 && used > 2) {
      const c = used / km * 100;
      if (c > 3 && c < 30) { S.cons = +(S.cons * 0.7 + c * 0.3).toFixed(1); save(); }
      learnRef = { fuel, dist: T.dist };
    }
  }

  /* ---------- التطبيقات ---------- */
  function launch(target) {
    if (NATIVE) { if (!Android.launch(target)) alert('التطبيق غير مثبت: ' + target); return; }
    if (/^(https?:|geo:|tel:|intent:)/.test(target)) { location.href = target; return; }
    location.href = `intent://#Intent;action=android.intent.action.MAIN;category=android.intent.category.LAUNCHER;package=${target};end`;
  }
  function renderApps() {
    $('appsTop').innerHTML = ''; $('appsBottom').innerHTML = '';
    S.apps.slice(0, 8).forEach((a, i) => {
      const box = i < 4 ? $('appsTop') : $('appsBottom');
      const b = document.createElement('button');
      b.className = 'app';
      const real = NATIVE && !/^(https?:|geo:|intent:)/.test(a.target) ? Android.appIcon(a.target) : '';
      b.innerHTML = real ? `<img class="ic real" alt="">` : `<span class="ic" style="background:${a.color || '#37474f'}">${a.icon || '◻'}</span>`;
      b.insertAdjacentHTML('beforeend', '<span></span>');
      if (real) b.firstChild.src = real;
      b.lastChild.textContent = a.name;
      let timer = null, longDone = false;
      b.addEventListener('pointerdown', () => { longDone = false; timer = setTimeout(() => { longDone = true; pickApp(i); }, 650); });
      ['pointerup', 'pointerleave', 'pointercancel'].forEach(ev => b.addEventListener(ev, () => clearTimeout(timer)));
      b.oncontextmenu = e => e.preventDefault();
      b.onclick = () => { if (!longDone) launch(a.target); };
      box.appendChild(b);
    });
  }
  function renderAppsEditor() {
    const ed = $('appsEditor'); ed.innerHTML = '';
    S.apps.forEach((a, i) => {
      const row = document.createElement('div'); row.className = 'app-edit';
      row.innerHTML = `<input type="text" data-k="icon"><input type="text" data-k="name" placeholder="الاسم"><input type="text" data-k="target" dir="ltr" placeholder="com.package.name"><button type="button">✕</button>`;
      row.querySelectorAll('input').forEach(inp => { inp.value = a[inp.dataset.k] || ''; inp.oninput = () => { a[inp.dataset.k] = inp.value; }; });
      row.querySelector('button').onclick = () => { S.apps.splice(i, 1); renderAppsEditor(); };
      ed.appendChild(row);
    });
  }

  /* ---------- كل التطبيقات (نسخة APK) ---------- */
  let installed = null;
  const getInstalled = () => installed || (installed = JSON.parse(Android.listApps()));
  /** ضغط مطوّل على أيقونة: استبدالها بتطبيق آخر */
  function pickApp(i) {
    if (navigator.vibrate) navigator.vibrate(30);
    if (!NATIVE) {
      const t = prompt('اسم حزمة التطبيق أو رابط بدل «' + S.apps[i].name + '»:', S.apps[i].target);
      if (t) { const n = prompt('الاسم:', S.apps[i].name) || t; S.apps[i] = { ...S.apps[i], name: n, target: t }; save(); renderApps(); }
      return;
    }
    openDrawer(i);
  }
  function openDrawer(pick) {
    const picking = typeof pick === 'number';
    $('drawerTitle').textContent = picking ? 'اختر تطبيقاً بدل «' + S.apps[pick].name + '»' : 'كل التطبيقات';
    const g = $('drawerGrid'); g.innerHTML = '';
    getInstalled().forEach(x => {
      const b = document.createElement('button'); b.className = 'app';
      b.innerHTML = '<img class="ic real" alt="" loading="lazy"><span></span>';
      b.lastChild.textContent = x.name;
      b.onclick = () => {
        $('drawer').close();
        if (picking) { S.apps[pick] = { name: x.name, target: x.pkg, icon: x.name.slice(0, 1), color: '#37474f' }; save(); renderApps(); }
        else launch(x.pkg);
      };
      g.appendChild(b);
      setTimeout(() => {
        const u = Android.appIcon(x.pkg);
        if (u) b.firstChild.src = u;
        else b.firstChild.outerHTML = `<span class="ic" style="background:#37474f">${x.name.slice(0, 1)}</span>`;
      }, 0);
    });
    $('drawer').showModal();
  }
  function fillAppPicker() {
    const sel = $('appPick'); sel.innerHTML = '<option value="">+ إضافة من التطبيقات المثبتة…</option>';
    getInstalled().forEach(x => sel.insertAdjacentHTML('beforeend', `<option value="${x.pkg}"></option>`) || (sel.lastChild.textContent = x.name));
  }

  /* ---------- الإعدادات ---------- */
  const fields = { sTank: 'tank', sCons: 'cons', sLearn: 'learn', sLowRange: 'lowRange', sLimit: 'limit', sBeep: 'beep', sSpeedCal: 'speedCal', sTheme: 'theme', sAccent: 'accent', sGaugeMax: 'gaugeMax', sWake: 'wake', sDemo: 'demo', sDigits: 'digits', sHijri: 'hijri', sCarColor: 'carColor', sStyle: 'style', sVoice: 'voice' };
  let snapshot;
  function openSettings() {
    snapshot = JSON.stringify(S);
    for (const [id, k] of Object.entries(fields)) { const el = $(id); el.type === 'checkbox' ? el.checked = S[k] : el.value = S[k]; }
    renderAppsEditor();
    if (NATIVE) { fillAppPicker(); fillObdDevices(); btDiag(); }
    $('settings').showModal();
  }
  $('settings').addEventListener('close', () => {
    // الإلغاء يعيد الإعدادات لكن يحافظ على ربط CAN والتنبيهات (قد تتغير عن بُعد أثناء فتح النافذة)
    if ($('settings').returnValue !== 'save') { S = Object.assign(JSON.parse(snapshot), { canMap: S.canMap, alertsOff: S.alertsOff }); return; }
    for (const [id, k] of Object.entries(fields)) {
      const el = $(id);
      S[k] = el.type === 'checkbox' ? el.checked : el.type === 'number' ? +el.value : el.value;
    }
    S.apps = S.apps.filter(a => a.name && a.target);
    save(); buildGauge(); renderApps(); tick(); wake(); demo(); render();
  });
  document.querySelectorAll('.tab').forEach(t => t.onclick = () => {
    document.querySelectorAll('.tab,.pane').forEach(e => e.classList.remove('active'));
    t.classList.add('active'); document.querySelector(`.pane[data-pane="${t.dataset.tab}"]`).classList.add('active');
  });
  $('btnAddApp').onclick = () => { S.apps.push({ icon: '◻', name: '', target: '', color: '#37474f' }); renderAppsEditor(); };
  $('btnSettings').onclick = openSettings;
  $('btnObd').onclick = async () => {
    if (NATIVE) {
      const opt = $('obdDev').selectedOptions[0], addr = $('obdDev').value;
      if (!addr) { log('اختر القطعة من القائمة. إن لم تظهر اضغط «بحث عن القطعة» والسيارة تعمل.'); return; }
      if (opt && opt.dataset.paired === '0') Android.btPair(addr);
      Android.obdConnect(addr); return;
    }
    try { await OBD.connect(); } catch (e) { log('خطأ: ' + e.message); setChip('obdChip', 'off'); }
  };
  $('btnObdOff').onclick = () => NATIVE ? Android.obdDisconnect() : OBD.disconnect();
  function fillObdDevices() {
    const sel = $('obdDev'), saved = Android.savedObd();
    const list = JSON.parse(Android.btDevices ? Android.btDevices() : Android.pairedDevices());
    const prev = sel.value;
    sel.innerHTML = list.length ? '' : '<option value="">لا توجد أجهزة — اضغط «بحث عن القطعة»</option>';
    list.sort((x, y) => (/obd|elm|v-?link/i.test(y.name) ? 1 : 0) - (/obd|elm|v-?link/i.test(x.name) ? 1 : 0));
    list.forEach(d => {
      const o = document.createElement('option'); o.value = d.address; o.dataset.paired = d.paired === false ? '0' : '1';
      o.textContent = `${d.name} (${d.address})${d.paired === false ? ' — غير مقترن' : ''}`;
      if (d.address === prev) o.selected = true;
      if (d.address === saved || (!saved && /obd|elm|v-?link/i.test(d.name))) o.selected = true;
      sel.appendChild(o);
    });
  }
  function btDiag() {
    if (!Android.btStatus) return;
    const s = JSON.parse(Android.btStatus());
    let t = `أندرويد ${s.android} • `;
    if (!s.hasAdapter) t += '⚠ لا يوجد بلوتوث أندرويد (بلوتوث الشاشة منفصل)';
    else if (!s.enabled) t += '⚠ بلوتوث أندرويد مطفأ';
    else t += `البلوتوث يعمل (${s.name || '—'}) • مقترن: ${s.bonded}`;
    $('btStatus').textContent = t;
    $('btnBtOn').style.display = s.hasAdapter && !s.enabled ? '' : 'none';
  }
  if (NATIVE) {
    document.body.classList.add('native');
    $('btnManual').onclick = () => {
      let v = $('obdManual').value.trim().toUpperCase().replace(/[^0-9A-F]/g, '');
      if (v.length !== 12) { log('العنوان يجب أن يكون 12 حرفاً/رقماً مثل 001DA568988B'); return; }
      v = v.match(/../g).join(':');
      $('obdManual').value = v;
      log('اتصال مباشر بـ ' + v);
      Android.btPair(v); Android.obdConnect(v);
    };
    $('btnDiagExport').onclick = () => { $('diagOut').textContent = 'جاري الحفظ…'; setTimeout(() => { $('diagOut').textContent = Android.diagExport() + '\n\n' + Android.diagReport(); }, 50); };
    /* ---- ربط أكواد CAN بالقيم (تعلّم تلقائي) ---- */
    const ints = v => (v.split('  ')[0].match(/-?\d+/g) || []).map(Number);
    // يفك رقماً من بايت واحد أو بايتين أو ثلاثة متتالية (ترتيب كبير/صغير)
    function decode(arr, m) {
      const b = arr.slice(m.i, m.i + m.n);
      if (b.length < m.n) return null;
      let x = 0;
      (m.le ? b.slice().reverse() : b).forEach(y => { x = x * 256 + (m.n > 1 ? (y & 255) : y); });
      return x / m.scale;
    }
    function findCodes(target, scales) {
      const d = JSON.parse(Android.canDump()), out = [];
      d.values.forEach(e => {
        if (e.n > 100 || e.k === '7:57') return; // تجاهل البيانات الخام السريعة و RPM
        const arr = ints(e.v);
        for (let i = 0; i < arr.length; i++) for (const n of [1, 2, 3]) for (const le of (n > 1 ? [false, true] : [false])) for (const scale of scales) {
          const m = { k: e.k, i, n, le, scale }, x = decode(arr, m);
          if (x != null && Math.abs(x - target) <= (target > 1000 ? 1 : 0.5)) out.push(m);
        }
      });
      return out;
    }
    const mapText = () => {
      const m = S.canMap || {};
      return ['range', 'odo', 'rpm'].map(k => m[k] ? `${{ range: 'المسافة المتبقية', odo: 'العداد', rpm: 'RPM' }[k]}: كود ${m[k].k} (بايت ${m[k].i}${m[k].n > 1 ? '×' + m[k].n : ''}${m[k].scale !== 1 ? ' ÷' + m[k].scale : ''})` : '').filter(Boolean).join('\n') || 'لا يوجد ربط بعد';
    };
    $('btnMap').onclick = () => {
      const msgs = [], m = S.canMap = S.canMap || {};
      const r = +$('mapRange').value, o = +$('mapOdo').value;
      if (r > 0) {
        // قد يعرضها التطبيق بالكيلو أو يخزنها بالميل أو ×10
        // الرقم كما يظهر (ميل أو كم)؛ اللانشر يعرضه دائماً بالكيلومتر
        const isMi = $('mapUnit').value === 'mi';
        let c = findCodes(r, [1, 0.1]).map(x => ({ ...x, mile: isMi }));
        if (!c.length) c = isMi ? findCodes(r * 1.609, [1, 0.1]) : findCodes(r / 1.609, [1, 0.1]).map(x => ({ ...x, mile: true }));
        c.sort((x, y) => x.n - y.n || x.i - y.i);
        if (c.length) { m.range = c[0]; msgs.push(`المسافة المتبقية ✔ اخترت ${m.range.k}${m.range.mile ? ' (ميل ← يُعرض بالكيلومتر)' : ''}` + (new Set(c.map(x => x.k)).size > 1 ? `\nاحتمالات أخرى: ${[...new Set(c.map(x => x.k))].filter(k => k !== m.range.k).slice(0, 8).join('، ')}` : '')); }
        else msgs.push('لم أجد المسافة المتبقية — افتح «معلومات أساسية» 10 ثوانٍ ثم حاول');
      }
      if (o > 0) {
        const c = findCodes(o, [1, 0.1]);
        if (c.length) { m.odo = c[0]; msgs.push(`العداد ✔ (${m.odo.k})`); } else msgs.push('لم أجد العداد');
      }
      if (!m.rpm) m.rpm = { k: '7:57', i: 0, n: 1, le: false, scale: 1 };
      save();
      $('mapOut').textContent = msgs.join('\n') + '\n\n' + mapText();
    };
    $('btnMapClear').onclick = () => { S.canMap = {}; save(); live.canRange = null; $('mapOut').textContent = mapText(); };

    let canTimer = null;
    function canRefresh() {
      if (!$('settings').open || !document.querySelector('.pane[data-pane="diag"]').classList.contains('active')) { clearInterval(canTimer); canTimer = null; return; }
      const d = JSON.parse(Android.canDump()), now = Date.now();
      $('canState').textContent = { on: 'متصل', wait: 'جاري الاتصال…', none: 'غير متاح', off: 'متوقف' }[d.state] || d.state;
      $('canOut').textContent = d.values.length ? d.values.slice(0, 150).map(x => {
        const ago = Math.round((now - x.at) / 1000);
        return `${x.k.padEnd(8)} = ${x.v}   (${x.n}× ، قبل ${ago}ث)`;
      }).join('\n') : 'لا توجد بيانات بعد — تأكد أن السيارة تعمل';
    }
    document.querySelector('.tab[data-tab="diag"]').addEventListener('click', () => {
      $('diagOut').textContent = Android.diagReport();
      $('mapOut').textContent = mapText();
      if (Android.canStart) { Android.canStart(); canRefresh(); clearInterval(canTimer); canTimer = setInterval(canRefresh, 1000); }
    });
    $('btnScan').onclick = () => { Android.btScan(); setTimeout(btDiag, 500); };
    $('btnBtOn').onclick = () => { Android.btEnable(); setTimeout(() => { btDiag(); fillObdDevices(); }, 3000); };
    $('btnBtSettings').onclick = () => Android.openBluetoothSettings();
    $('btnRefreshDev').onclick = fillObdDevices;
    $('btnHome').onclick = () => Android.openHomeSettings();
    $('btnDrawer').onclick = openDrawer;
    $('appPick').onchange = e => {
      const x = getInstalled().find(i => i.pkg === e.target.value);
      if (x) { S.apps.push({ icon: '◻', name: x.name, target: x.pkg, color: '#37474f' }); renderAppsEditor(); }
      e.target.value = '';
    };
  }

  /* ---------- الوقود اليدوي ---------- */
  $('btnRefuel').onclick = () => {
    if (S.learn && T.sinceRefuel > 80 && live.obdFuel == null) {
      const v = prompt(`قطعت ${T.sinceRefuel.toFixed(0)} كم منذ آخر تعبئة كاملة.\nكم لتر عبّأت الآن؟ (لحساب الاستهلاك الحقيقي — اتركه فارغاً للتخطي)`);
      const l = parseFloat(v);
      if (l > 0) { const c = l / T.sinceRefuel * 100; if (c > 3 && c < 30) { S.cons = +c.toFixed(1); save(); } }
    }
    T.fuelL = S.tank; T.sinceRefuel = 0; saveTrip(); render();
  };
  $('btnFuelSet').onclick = () => {
    const v = Math.round(fuelPct());
    $('fuelDlgRange').value = v; $('fuelDlgVal').textContent = v; $('fuelDlg').showModal();
  };
  $('fuelDlgRange').oninput = e => $('fuelDlgVal').textContent = e.target.value;
  document.querySelectorAll('.quick button').forEach(b => b.onclick = () => { $('fuelDlgRange').value = b.dataset.v; $('fuelDlgVal').textContent = b.dataset.v; });
  $('fuelDlg').addEventListener('close', () => {
    if ($('fuelDlg').returnValue === 'ok') { T.fuelL = $('fuelDlgRange').value / 100 * S.tank; saveTrip(); render(); }
  });
  $('btnTripReset').onclick = () => { if (confirm('تصفير عداد الرحلة؟')) { Object.assign(T, { dist: 0, drive: 0, max: 0 }); saveTrip(); render(); } };

  /* ---------- أدوات ---------- */
  let actx;
  function beep() {
    try {
      actx = actx || new AudioContext();
      const o = actx.createOscillator(), g = actx.createGain();
      o.frequency.value = 880; o.connect(g); g.connect(actx.destination);
      g.gain.setValueAtTime(.25, actx.currentTime); g.gain.exponentialRampToValueAtTime(.001, actx.currentTime + .5);
      o.start(); o.stop(actx.currentTime + .5);
    } catch (e) {}
  }
  let lock = null;
  async function wake() {
    try {
      if (S.wake && 'wakeLock' in navigator && !lock) { lock = await navigator.wakeLock.request('screen'); lock.onrelease = () => lock = null; }
      if (!S.wake && lock) { lock.release(); lock = null; }
    } catch (e) {}
  }
  document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && wake());
  $('btnFull').onclick = () => NATIVE ? Android.setFullscreen(!Android.isFullscreen()) : document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen().catch(() => {});

  let demoTimer = null, demoT = 0;
  function demo() {
    clearInterval(demoTimer); demoTimer = null;
    if (!S.demo) return;
    live.src = 'DEMO'; live.heading = 45; live.alt = 32; live.coolant = 88; live.rpm = 2100;
    demoTimer = setInterval(() => {
      demoT += 0.5;
      const v = 70 + 45 * Math.sin(demoT / 6) + 10 * Math.sin(demoT / 1.7);
      live.rpm = 900 + v * 22; live.heading = (live.heading + 0.4) % 360;
      onMotion(Math.max(0, v), Math.max(0, v) * 0.5 / 3600, 0.5);
    }, 500);
  }

  /* ---------- البوصلة حول السيارة (السيارة ثابتة للأعلى والبوصلة تدور) ---------- */
  function buildRose() {
    const g = $('rose'); if (g.childNodes.length) return;
    let h = '';
    for (let d = 0; d < 360; d += 10) {
      const m = d % 30 === 0, a = (d - 90) * Math.PI / 180, r1 = 61, r2 = m ? 54 : 57.5;
      h += `<line class="${m ? 'm' : ''}" x1="${(r1 * Math.cos(a)).toFixed(2)}" y1="${(r1 * Math.sin(a)).toFixed(2)}" x2="${(r2 * Math.cos(a)).toFixed(2)}" y2="${(r2 * Math.sin(a)).toFixed(2)}"/>`;
    }
    [['ش', 0, 'n'], ['ق', 90, ''], ['ج', 180, ''], ['غ', 270, '']].forEach(([t, d, c]) => {
      const a = (d - 90) * Math.PI / 180;
      h += `<text class="${c}" data-x="${(46 * Math.cos(a)).toFixed(2)}" data-y="${(46 * Math.sin(a)).toFixed(2)}" x="${(46 * Math.cos(a)).toFixed(2)}" y="${(46 * Math.sin(a)).toFixed(2)}">${t}</text>`;
    });
    g.innerHTML = h;
  }
  let roseDeg = 0, lastFrame = performance.now();
  function frame(t) {
    const dt = Math.min(0.1, (t - lastFrame) / 1000); lastFrame = t;
    if (live.heading != null) {
      const diff = ((live.heading - roseDeg) % 360 + 540) % 360 - 180; // أقصر اتجاه للدوران
      if (Math.abs(diff) > 0.05) {
        roseDeg = (roseDeg + diff * Math.min(1, dt * 4) + 360) % 360;
        $('rose').setAttribute('transform', `rotate(${(-roseDeg).toFixed(2)})`);
        $('rose').querySelectorAll('text').forEach(x => x.setAttribute('transform', `rotate(${roseDeg.toFixed(2)} ${x.dataset.x} ${x.dataset.y})`));
      }
    }
    $('carWrap').classList.toggle('nohead', live.heading == null);
    $('car').classList.toggle('brake', Date.now() < brakeUntil || (live.speed < 2 && live.gpsOk));
    requestAnimationFrame(frame);
  }
  requestAnimationFrame(frame);

  /* ---------- بيانات من تطبيق أندرويد (GPS + OBD بلوتوث كلاسيكي) ---------- */
  window.onNative = d => {
    live.gpsOk = d.gps; if (d.gps) live.lastFix = Date.now();
    setChip('gpsChip', d.gps ? 'on' : 'wait');
    live.obdOn = d.obd === 'on'; setChip('obdChip', d.obd);
    if (d.heading != null) live.heading = d.heading;
    if (d.lat != null) { live.lat = d.lat; live.lon = d.lon; updateMap(); }
    if (d.alt != null) live.alt = d.alt;
    if (d.rpm != null) live.rpm = d.rpm;
    if (d.coolant != null) live.coolant = d.coolant;
    let fuel = d.fuel != null ? d.fuel : (d.fuelL != null ? d.fuelL / S.tank * 100 : null);
    if (fuel != null) {
      fuel = Math.min(100, fuel);
      if (S.learn && live.obdFuel != null) learnFromObd(fuel);
      live.obdFuel = fuel; T.fuelL = fuel / 100 * S.tank;
    } else if (!live.obdOn) live.obdFuel = null;
    if (d.fuelUnsupported) live.fuelUnsupported = true;
    if (d.log) log(d.log);
    if (d.devices && $('settings').open) { fillObdDevices(); btDiag(); }
    if (S.demo) return;
    live.src = d.src;
    onMotion(d.speed, d.km, 0);
    if (d.drive > 0) T.drive += d.drive;
  };
  // زر الرجوع / Home في أندرويد: يغلق النوافذ المفتوحة
  window.onBack = () => document.querySelectorAll('dialog[open]').forEach(x => x.close());

  /* ---------- الخريطة (الملاحة في الوسط) ---------- */
  let map = null, tiles = null, carMk = null, follow = true, followAt = 0, mapLight = null, tileOk = false;
  const TILE = l => l ? 'https://{s}.basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png' : 'https://{s}.basemaps.cartocdn.com/dark_all/{z}/{x}/{y}{r}.png';
  function setMapTheme(light) {
    if (!map || mapLight === light) return;
    mapLight = light;
    if (tiles) map.removeLayer(tiles);
    tiles = L.tileLayer(TILE(light), { subdomains: 'abcd', maxZoom: 19, attribution: '© OpenStreetMap © CARTO' }).addTo(map);
    tiles.on('tileload', () => { if (!tileOk) { tileOk = true; mapMsg(); } });
    tiles.on('tileerror', () => { if (!tileOk) mapMsg('الخريطة تحتاج إنترنت'); });
  }
  function mapMsg(t) { $('mapMsg').textContent = t || ''; $('mapMsg').hidden = !t; }
  function initMap() {
    if (!window.L) { mapMsg('تعذر تحميل الخريطة'); return; }
    let last = null; try { last = JSON.parse(localStorage.getItem('lastPos')); } catch (e) {} if (!last || last.lat == null) last = null;
    map = L.map('map', { zoomControl: false, attributionControl: true, zoomSnap: 0.5 }).setView(last ? [last.lat, last.lon] : [23.59, 58.41], last ? 16 : 11);
    map.attributionControl.setPrefix(false);
    setMapTheme(document.body.classList.contains('light'));
    carMk = L.marker(last ? [last.lat, last.lon] : [0, 0], { icon: L.divIcon({ className: 'car-dot', html: '<i></i>', iconSize: [36, 36], iconAnchor: [18, 18] }), interactive: false });
    if (last) carMk.addTo(map);
    map.on('dragstart', () => { follow = false; followAt = Date.now(); });
    if (!last) mapMsg('جاري تحديد الموقع…');
    setTimeout(() => map.invalidateSize(), 300);
  }
  let lastPosSave = 0;
  function updateMap() {
    if (!map || live.lat == null) return;
    const ll = [live.lat, live.lon];
    if (!map.hasLayer(carMk)) { carMk.addTo(map); map.setView(ll, 16); if (tileOk) mapMsg(); else if ($('mapMsg').textContent.startsWith('جاري')) mapMsg(); }
    carMk.setLatLng(ll);
    const el = carMk.getElement(); if (el) el.firstChild.style.transform = `rotate(${live.heading || 0}deg)`;
    if (!follow && Date.now() - followAt > 15000) follow = true;
    if (follow) map.panTo(ll, { animate: true, duration: 0.6 });
    if (Date.now() - lastPosSave > 60000) { lastPosSave = Date.now(); localStorage.setItem('lastPos', JSON.stringify({ lat: live.lat, lon: live.lon })); }
  }
  $('btnZoomIn').onclick = () => map && map.zoomIn();
  $('btnZoomOut').onclick = () => map && map.zoomOut();
  $('btnRecenter').onclick = () => { follow = true; if (map && live.lat != null) map.setView([live.lat, live.lon], Math.max(map.getZoom(), 16)); };
  const MAPS = 'com.google.android.apps.maps';
  $('btnNavMaps').onclick = () => launch(MAPS);
  $('btnNavWaze').onclick = () => launch('com.waze');
  // المنزل: ضغط = ملاحة للمنزل، ضغط مطوّل = حفظ الموقع الحالي كمنزل
  (() => {
    const b = $('btnNavHome'); let t = null, long = false;
    const saveHome = () => {
      if (live.lat == null) return alert('انتظر تحديد الموقع أولاً');
      if (confirm('حفظ موقعك الحالي كـ«المنزل»؟')) { S.home = { lat: +live.lat.toFixed(6), lon: +live.lon.toFixed(6) }; save(); }
    };
    b.addEventListener('pointerdown', () => { long = false; t = setTimeout(() => { long = true; saveHome(); }, 700); });
    ['pointerup', 'pointerleave', 'pointercancel'].forEach(e => b.addEventListener(e, () => clearTimeout(t)));
    b.onclick = () => {
      if (long) return;
      if (!S.home) return saveHome();
      const q = S.home.lat + ',' + S.home.lon;
      launch(NATIVE ? `intent:google.navigation:q=${q}#Intent;package=${MAPS};end` : `https://www.google.com/maps/dir/?api=1&destination=${q}&travelmode=driving`);
    };
  })();
  initMap();

  /* ---------- التنبيهات الصوتية ---------- */
  // تنبيهات من السيارة (تحتاج ربط كود CAN بنفس الاسم) — moving: فقط أثناء الحركة
  const CAR_ALERTS = [
    { id: 'door_fl', name: 'باب السائق', msg: 'باب السائق مفتوح' },
    { id: 'door_fr', name: 'باب الراكب الأمامي', msg: 'باب الراكب الأمامي مفتوح' },
    { id: 'door_rl', name: 'الباب الخلفي الأيسر', msg: 'الباب الخلفي الأيسر مفتوح' },
    { id: 'door_rr', name: 'الباب الخلفي الأيمن', msg: 'الباب الخلفي الأيمن مفتوح' },
    { id: 'trunk', name: 'الصندوق', msg: 'الصندوق مفتوح' },
    { id: 'hood', name: 'غطاء المحرك', msg: 'غطاء المحرك مفتوح' },
    { id: 'belt_d', name: 'حزام السائق', msg: 'يرجى ربط حزام الأمان', moving: true },
    { id: 'belt_p', name: 'حزام الراكب الأمامي', msg: 'يرجى ربط حزام الراكب الأمامي', moving: true },
    { id: 'handbrake', name: 'فرامل اليد أثناء السير', msg: 'فرامل اليد مرفوعة', moving: true }
  ];
  const SYS_ALERTS = [
    { id: 'speed', name: 'تجاوز حد السرعة' },
    { id: 'fuel', name: 'انخفاض الوقود' },
    { id: 'heat', name: 'ارتفاع حرارة المحرك' }
  ];
  let activeCar = [];
  const lastSaid = {}, wasOn = {};
  function say(text) {
    if (!S.voice) return;
    if (NATIVE && Android.speak) { Android.speak(text); return; }
    try { const u = new SpeechSynthesisUtterance(text); u.lang = 'ar-SA'; speechSynthesis.speak(u); } catch (e) { beep(); }
  }
  const enabled = id => !(S.alertsOff || {})[id];
  /** تنبيه مع تكرار كل every ms طالما الحالة قائمة */
  function alertIf(id, on, text, every) {
    if (!on) { wasOn[id] = false; return; }
    const now = Date.now();
    if (!wasOn[id] || (every && now - (lastSaid[id] || 0) > every)) { if (enabled(id)) say(text); lastSaid[id] = now; }
    wasOn[id] = true;
  }
  let fuelWarned = false;
  function checkAlerts() {
    const v = live.speed || 0, moving = v > 8;
    // من السيارة
    activeCar = [];
    CAR_ALERTS.forEach(a => {
      const x = canRead(a.id);
      const vis = $('v_' + a.id); if (vis) vis.classList.toggle('open', x === 1);
      const on = x === 1 && (!a.moving || moving);
      if (on && enabled(a.id)) activeCar.push(a.msg);
      alertIf(a.id, on, a.msg, moving ? 20000 : 0);
    });
    // تجاوز السرعة (مع هامش لتجنب التكرار عند الحد)
    const over = v > S.limit || (wasOn.speed && v > S.limit - 3);
    alertIf('speed', over, 'تجاوزت السرعة المحددة، ' + S.limit + ' كيلومتر في الساعة', 30000);
    // الوقود
    const pct = fuelPct(), range = live.canRange != null ? live.canRange : pct / 100 * S.tank / (S.cons / 100);
    if (range <= S.lowRange && !fuelWarned) { fuelWarned = true; if (enabled('fuel')) say('الوقود منخفض، المسافة المتبقية ' + Math.round(range) + ' كيلومتر'); }
    if (range > S.lowRange + 15) fuelWarned = false;
    // الحرارة
    alertIf('heat', live.coolant != null && live.coolant >= 110, 'تحذير، حرارة المحرك مرتفعة', 60000);
  }
  setInterval(checkAlerts, 1000);
  function renderAlertList() {
    const box = $('alertList'); box.innerHTML = '';
    [...SYS_ALERTS.map(a => ({ ...a, sys: true })), ...CAR_ALERTS].forEach(a => {
      const row = document.createElement('label'); row.className = 'check';
      const linked = a.sys || !!(S.canMap || {})[a.id];
      row.innerHTML = `<input type="checkbox"> <span></span><span class="grow"></span><small class="${linked ? 'ok' : 'off'}">${a.sys ? 'يعمل' : linked ? 'مربوط ✔' : 'غير مربوط'}</small>`;
      row.children[1].textContent = a.name;
      const cb = row.querySelector('input');
      cb.checked = enabled(a.id);
      cb.onchange = () => { S.alertsOff = S.alertsOff || {}; if (cb.checked) delete S.alertsOff[a.id]; else S.alertsOff[a.id] = true; save(); };
      box.appendChild(row);
    });
    if (NATIVE && Android.ttsStatus) {
      const t = JSON.parse(Android.ttsStatus());
      $('ttsState').textContent = !t.ready ? 'جاري تجهيز محرك النطق…' : t.arabic ? '✔ النطق العربي جاهز (' + (t.engine || '') + ')' : '⚠ محرك النطق لا يدعم العربية — ثبّت «Google Text-to-Speech» واختر العربية من إعدادات النطق';
    } else $('ttsState').textContent = 'speechSynthesis' in window ? 'النطق من المتصفح' : 'المتصفح لا يدعم النطق';
  }
  $('btnVoiceTest').onclick = () => { const o = S.voice; S.voice = true; say('مرحباً، باب الراكب الأمامي مفتوح'); S.voice = o; setTimeout(renderAlertList, 1500); };
  if ($('btnTtsSet')) $('btnTtsSet').onclick = () => Android.openTtsSettings && Android.openTtsSettings();
  document.querySelector('.tab[data-tab="alerts"]').addEventListener('click', renderAlertList);

  /* ---------- الخلفيات ---------- */
  const BG_TARGETS = [['speed', 'خلفية العداد والتطبيقات', '.speed-card'], ['fuel', 'خلفية الوقود والمسافة', '.fuel-card'], ['page', 'خلفية الشاشة كاملة', '#app']];
  const BG_PRESETS = {
    def: ['افتراضي', ''],
    carbon: ['كربون', 'repeating-linear-gradient(45deg,#17191d 0 4px,#0c0d10 4px 8px)'],
    black: ['أسود', '#000'],
    navy: ['أزرق ليلي', 'linear-gradient(160deg,#0d2244,#040a15)'],
    red: ['أحمر داكن', 'linear-gradient(160deg,#4a0b14,#120305)'],
    purple: ['بنفسجي', 'linear-gradient(160deg,#30154a,#0b0613)'],
    green: ['أخضر داكن', 'linear-gradient(160deg,#0c3a2f,#03100c)'],
    sunset: ['غروب', 'linear-gradient(160deg,#5a2408,#2a0c2c 60%,#0a0612)'],
    steel: ['معدني', 'linear-gradient(160deg,#3a4049,#14171b 55%,#262a30)'],
    grid: ['شبكة', 'linear-gradient(rgba(255,255,255,.05) 1px,transparent 1px) 0 0/22px 22px,linear-gradient(90deg,rgba(255,255,255,.05) 1px,transparent 1px) 0 0/22px 22px,#07090c'],
    img: ['📷 صورة', '']
  };
  const BG = Object.assign({ dim: 40 }, load('bg', {}));
  const saveBg = () => localStorage.setItem('bg', JSON.stringify(BG));
  function applyBg() {
    BG_TARGETS.forEach(([k, , sel]) => {
      const el = document.querySelector(sel), p = BG[k] || 'def';
      if (!el) return;
      let css = BG_PRESETS[p] ? BG_PRESETS[p][1] : '';
      if (p === 'img') {
        const img = localStorage.getItem('bgimg_' + k);
        const d = (BG.dim || 0) / 100;
        css = img ? `linear-gradient(rgba(0,0,0,${d}),rgba(0,0,0,${d})),url("${img}") center/cover no-repeat` : '';
      }
      el.style.background = css;
      el.classList.toggle('bg-custom', !!css);
    });
  }
  function pickBgImage(k) {
    const inp = document.createElement('input');
    inp.type = 'file'; inp.accept = 'image/*';
    inp.onchange = () => {
      const f = inp.files && inp.files[0]; if (!f) return;
      const rd = new FileReader();
      rd.onload = () => {
        const im = new Image();
        im.onload = () => {
          const sc = Math.min(1, 1280 / Math.max(im.width, im.height));
          const c = document.createElement('canvas');
          c.width = Math.round(im.width * sc); c.height = Math.round(im.height * sc);
          c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
          try {
            localStorage.setItem('bgimg_' + k, c.toDataURL('image/jpeg', 0.82));
            BG[k] = 'img'; saveBg(); applyBg(); renderBgEditor();
          } catch (e) { alert('الصورة كبيرة جداً، جرّب صورة أصغر'); }
        };
        im.src = rd.result;
      };
      rd.readAsDataURL(f);
    };
    inp.click();
  }
  function renderBgEditor() {
    const box = $('bgEditor'); box.innerHTML = '';
    BG_TARGETS.forEach(([k, name]) => {
      const row = document.createElement('label');
      row.innerHTML = `<span></span><span class="grow"></span><select></select><button type="button" class="btn ghost">📷</button>`;
      row.firstChild.textContent = name;
      const sel = row.querySelector('select');
      Object.entries(BG_PRESETS).forEach(([v, [t]]) => { const o = document.createElement('option'); o.value = v; o.textContent = t; sel.appendChild(o); });
      sel.value = BG[k] || 'def';
      sel.onchange = () => {
        if (sel.value === 'img' && !localStorage.getItem('bgimg_' + k)) { sel.value = BG[k] || 'def'; return pickBgImage(k); }
        BG[k] = sel.value; saveBg(); applyBg();
      };
      row.querySelector('button').onclick = e => { e.preventDefault(); pickBgImage(k); };
      box.appendChild(row);
    });
    $('bgDim').value = BG.dim;
  }
  $('bgDim').oninput = () => { BG.dim = +$('bgDim').value; saveBg(); applyBg(); };
  renderBgEditor(); applyBg();


  if (NATIVE) {
    if (Android.exitApp) $('btnExit').onclick = () => { if (confirm('الخروج من اللانشر وإيقافه؟')) Android.exitApp(); };
    window.remoteSetMap = (name, m) => {
      S.canMap = S.canMap || {};
      if (m) S.canMap[name] = m; else delete S.canMap[name];
      save();
      return 'تم — ' + name + ' = ' + JSON.stringify(S.canMap[name] || null) + ' | القيمة الآن: ' + canRead(name);
    };
    const rdShow = () => {
      if (!Android.rdStatus) return;
      const r = JSON.parse(Android.rdStatus());
      const t = { off: 'متوقف', wait: 'جاري الاتصال…', on: 'متصل ✔', err: 'خطأ' }[r.state] || r.state;
      $('rdState').textContent = (r.state !== 'off' && r.info ? r.info : t) + (r.hasToken ? '' : ' (لا يوجد رمز)');
    };
    if (Android.rdSet) {
      $('btnRdOn').onclick = () => { Android.rdSet($('rdToken').value, true); $('rdToken').value = ''; rdShow(); setTimeout(rdShow, 4000); };
      $('btnRdOff').onclick = () => { Android.rdSet('', false); rdShow(); };
      $('btnRdNew').onclick = () => launch('https://github.com/settings/personal-access-tokens/new');
      document.querySelector('.tab[data-tab="diag"]').addEventListener('click', rdShow);
      setInterval(() => { if ($('settings').open) rdShow(); }, 3000);
    }
    if (Android.reportUi) setInterval(() => {
      try {
        Android.reportUi(JSON.stringify({
          settings: { ...S, apps: undefined }, trip: T,
          live: { speed: live.speed, src: live.src, rpm: live.rpm, coolant: live.coolant, canRange: live.canRange, odo: live.odo, obdOn: live.obdOn, obdFuel: live.obdFuel },
          range: $('range') ? $('range').textContent : null, note: $('rangeNote') ? $('rangeNote').textContent : null,
          screen: innerWidth + 'x' + innerHeight
        }));
      } catch (e) {}
    }, 5000);
  }

  /* ---------- قراءة القيم المربوطة من CAN ---------- */
  function canRead(name) {
    const m = (S.canMap || {})[name];
    if (!m || !NATIVE || !Android.canGet) return null;
    const v = Android.canGet(m.k);
    if (!v) return null;
    const arr = (v.split('  ')[0].match(/-?\d+/g) || []).map(Number);
    const b = arr.slice(m.i, m.i + m.n);
    if (b.length < m.n) return null;
    let x = 0;
    (m.le ? b.slice().reverse() : b).forEach(y => { x = x * 256 + (m.n > 1 ? (y & 255) : y); });
    if (m.bit != null) { x = (x >> m.bit) & 1; return m.inv ? 1 - x : x; }
    x = x / m.scale;
    return m.mile ? x * 1.609 : x;
  }
  if (NATIVE) setInterval(() => {
    const r = canRead('range');
    live.canRange = r != null && r >= 0 && r < 1500 ? r : null;
    if (live.canRange != null) T.fuelL = Math.min(S.tank, live.canRange * S.cons / 100);
    const rpm = canRead('rpm');
    if (rpm != null && rpm >= 0 && rpm < 9000 && live.obdFuel == null && !live.obdOn) live.rpm = rpm;
    live.odo = canRead('odo');
  }, 1000);

  /* ---------- بدء التشغيل ---------- */
  buildGauge(); renderApps(); tick(); drawSpeed(0); render();
  setInterval(tick, 10000);
  setInterval(render, 1000);
  setInterval(saveTrip, 5000);
  window.addEventListener('pagehide', saveTrip);
  if (!NATIVE) startGPS();
  wake(); demo();
  document.addEventListener('click', wake, { once: true });
  if (!NATIVE && !OBD.supported()) $('btnObd').disabled = true;
  if (!NATIVE && 'serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});
})();
