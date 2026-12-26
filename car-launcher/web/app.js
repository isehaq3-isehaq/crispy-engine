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
    tank: 64, cons: 9.5, rangeFull: 491, learn: true, lowRange: 60, limit: 120, beep: true, speedCal: 0,
    theme: 'auto', accent: 'teal', gaugeMax: 220, wake: true, demo: false, digits: 'arab', hijri: true, carColor: '#eef0ee', style: 'classic', voice: true, alertsOff: {}, apps: DEFAULT_APPS,
  };
  const load = (k, d) => { try { return { ...d, ...JSON.parse(localStorage.getItem(k) || '{}') }; } catch { return { ...d }; } };
  let S = load('settings', DEF);
  /* ---------- أنواع السيارات ----------
     كل نوع يحمل ربط CAN الافتراضي وسعة الخزان ومفتاح متوسط الاستهلاك.
     ربط CAN المكتشف عن بعد يُحفظ لكل سيارة على حدة (S.carMaps). */
  const CARS = {
    camry: {
      name: 'تويوتا كامري 2012–2017 (صندوق Raise)', cons: 11, tank: 64, rangeFull: 491, econ: ['7:2035', 4],
      canMap: {
        range: { k: '7:2033', i: 7, n: 2, le: false, scale: 1, mile: true },   // المسافة المتبقية بالميل (الإطار 0x21)
        door_fl: { k: '7:74', i: 0, n: 1, le: false, scale: 1 }, door_fr: { k: '7:75', i: 0, n: 1, le: false, scale: 1 },
        door_rl: { k: '7:76', i: 0, n: 1, le: false, scale: 1 }, door_rr: { k: '7:77', i: 0, n: 1, le: false, scale: 1 },
        trunk: { k: '7:78', i: 0, n: 1, le: false, scale: 1 },
        rpm: { k: '7:57', i: 0, n: 1, le: false, scale: 1 },
        gear: { k: '7:41', i: 0, n: 1, le: false, scale: 1, vals: { 1: 'R' } },
      },
    },
    // تاهو 2009 (GMT900): خزان 26 جالون ≈ 98 لتر؛ ربط CAN يُكتشف عن بعد في السيارة نفسها
    tahoe: { name: 'شفروليه تاهو 2007–2014', cons: 17, tank: 98, rangeFull: 620, econ: ['', 0], canMap: {} },
    other: { name: 'سيارة أخرى (GPS / OBD — وCAN بعد الربط عن بعد)', cons: 10, tank: 60, rangeFull: 500, econ: ['', 0], canMap: {} },
  };
  if (!CARS[S.car]) S.car = 'camry';   // المستخدمون الحاليون: كامري
  S.carMaps = S.carMaps || {};
  S.canMap = S.canMap || {};
  if (S.canMap.gear && S.canMap.gear.learned) delete S.canMap.gear;   // تعلّم خاطئ سابق
  for (const [id, m] of Object.entries(CARS[S.car].canMap)) if (!S.canMap[id]) S.canMap[id] = { ...m };
  if (S.car === 'tahoe' && !S.tahoeV1) { S.tahoeV1 = 1; S.cons = 17; }
  if (!S.fuelV2) { S.fuelV2 = 1; S.tank = CARS[S.car].tank; S.rangeFull = CARS[S.car].rangeFull; }
  localStorage.setItem('settings', JSON.stringify(S));
  function applyEconKey() { if (window.Android && Android.setEconKey) try { const e = CARS[S.car].econ; Android.setEconKey(e[0], e[1]); } catch {} }
  function switchCar(from, to) {
    S.carMaps[from] = S.canMap;                       // احفظ ربط السيارة السابقة
    const P = CARS[to];
    S.canMap = S.carMaps[to] || JSON.parse(JSON.stringify(P.canMap));
    S.tank = P.tank; S.rangeFull = P.rangeFull; S.cons = P.cons;
    live.canRange = null; applyEconKey();
  }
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
    buildRose(); buildSuper();
    $('limitView').textContent = S.limit;
  }
  // نمط «سوبر كار»: قوس دوران المحرك من مقاطع مضيئة
  const SC = [150, 168], SR1 = 106, SR2 = 130, SA0 = 158, SSW = 224, SN = 36, SMAX = 7000, SRED = 6000;
  const spt = (deg, r) => { const a = deg * Math.PI / 180; return [SC[0] + r * Math.cos(a), SC[1] + r * Math.sin(a)]; };
  let sSegs = [], sLit = -1;
  function buildSuper() {
    const g = $('sSegs'); g.innerHTML = ''; $('sNums').innerHTML = '';
    const step = SSW / SN;
    for (let i = 0; i < SN; i++) {
      const a1 = SA0 + i * step + 0.9, a2 = SA0 + (i + 1) * step - 0.9;
      const ro = SR2 - (i % 5 === 0 ? 0 : 3);
      const p = [spt(a1, SR1), spt(a1, ro), spt(a2, ro), spt(a2, SR1)].map(q => q.map(n => n.toFixed(1)).join(' '));
      const red = (i + 1) / SN * SMAX > SRED;
      g.insertAdjacentHTML('beforeend', `<path class="s-seg${red ? ' red' : ''}" d="M${p.join(' L')}Z"/>`);
    }
    sSegs = [...g.children]; sLit = -1;
    for (let k = 0; k <= SMAX / 1000; k++) {
      const [x, y] = spt(SA0 + SSW * k * 1000 / SMAX, SR1 - 17);
      $('sNums').insertAdjacentHTML('beforeend', `<text class="${k * 1000 >= SRED ? 'red' : ''}" x="${x.toFixed(1)}" y="${(y + 6).toFixed(1)}">${k}</text>`);
    }
    const [x1, y1] = spt(SA0, SR2 + 6), [x2, y2] = spt(SA0 + SSW, SR2 + 6);
    $('sRim').setAttribute('d', `M${x1} ${y1} A${SR2 + 6} ${SR2 + 6} 0 1 1 ${x2} ${y2}`);
  }
  function drawSuper(v) {
    if (S.style !== 'super' || !sSegs.length) return;
    const f = live.rpm != null ? live.rpm / SMAX : 0; // بلا قراءة حقيقية: القوس فارغ (لا تقدير من السرعة)
    const n = Math.round(Math.max(0, Math.min(1, f)) * SN);
    if (n === sLit) return; sLit = n;
    sSegs.forEach((el, i) => el.classList.toggle('on', i < n));
  }
  let gearShown = null;
  function drawGear() {
    const g = live.gear || 'P', key = g + live.gearReal;
    if (key === gearShown) return; gearShown = key;
    const box = $('gearBox'), el = $('gearLetter');
    el.textContent = g; el.dataset.g = g[0];
    box.classList.toggle('guess', !live.gearReal);
    box.classList.remove('pop'); void box.offsetWidth; box.classList.add('pop');
  }
  function drawSpeed(v) {
    drawSuper(v);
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
    // الشكل الرياضي والسوبر كار داكنان دائماً (الأرقام بيضاء ومتوهجة — لا تُقرأ على خلفية فاتحة)
    const light = S.style === 'classic' && (S.theme === 'light' || (S.theme === 'auto' && h >= 6 && h < 17));
    document.body.classList.toggle('light', light);
    document.body.className = document.body.className.replace(/accent-\w+/g, '').trim();
    if (S.accent !== 'teal') document.body.classList.add('accent-' + S.accent);
    setMapTheme(light);
    document.body.classList.toggle('sport', S.style === 'sport' || S.style === 'super');
    document.body.classList.toggle('super', S.style === 'super');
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
    const e = live.econ;
    $('consNote').textContent = S.learn && e && e.l100 ? `ل/100كم • ${e.carMpg} MPG` : 'ل/100كم';
    $('trip').textContent = T.dist.toFixed(1);
    const m = Math.floor(T.drive / 60);
    $('tripTime').textContent = Math.floor(m / 60) + ':' + String(m % 60).padStart(2, '0');
    $('avg').textContent = T.drive > 30 ? Math.round(T.dist / (T.drive / 3600)) : 0;
    $('max').textContent = Math.round(T.max);
    $('coolant').textContent = live.coolant ?? '—';
    if (live.rpm != null) { $('rpmWrap').hidden = false; $('rpm').textContent = Math.round(live.rpm); }
    drawSuper(live.speed);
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

  /* ---------- الواي فاي ---------- */
  const WIFI = { st: {}, pick: null, scanT: 0 };
  const jparse = (t, d) => { try { return JSON.parse(t); } catch (e) { return d; } };
  function wifiRefresh() {
    if (!NATIVE || !Android.wifiStatus) return;
    const st = WIFI.st = jparse(Android.wifiStatus(), {});
    const chip = $('wifiChip');
    chip.classList.remove('on', 'wait');
    if (st.connected) chip.classList.add('on'); else if (st.enabled) chip.classList.add('wait');
    $('wifiName').textContent = st.connected ? st.ssid : (st.enabled ? 'غير متصل' : 'مطفأ');
    $('wifiBars').querySelectorAll('i').forEach((b, i) => b.classList.toggle('on', st.connected && i < st.level));
    if ($('wifiDlg').open) {
      $('wifiOn').checked = !!st.enabled; $('wifiAutoChk').checked = !!st.auto;
      $('wifiNow').textContent = st.connected ? '— متصل بـ ' + st.ssid : '';
    }
  }
  const bars = l => '<span class="wbars">' + [0, 1, 2, 3].map(i => `<i class="${i < l ? 'on' : ''}"></i>`).join('') + '</span>';
  function wifiList() {
    const list = jparse(Android.wifiResults(), []), box = $('wifiList');
    if (!WIFI.st.enabled) { box.innerHTML = '<p class="hint">الواي فاي مطفأ</p>'; return; }
    if (!list.length) { box.innerHTML = '<p class="hint">جاري البحث… (إن لم تظهر شبكات تأكد من إذن الموقع)</p>'; return; }
    box.innerHTML = '';
    list.forEach(n => {
      const b = document.createElement('button'); b.type = 'button';
      b.className = 'wifi-net' + (n.current ? ' cur' : '');
      b.innerHTML = `${bars(n.level)}<span class="wn"></span><small>${n.current ? 'متصل' : n.saved ? 'محفوظة' : ''}</small>${n.secure ? '🔒' : ''}`;
      b.querySelector('.wn').textContent = n.ssid;
      b.onclick = () => wifiPick(n);
      box.appendChild(b);
    });
  }
  function wifiPick(n) {
    if (n.current) return;
    if (n.saved || !n.secure) { wifiDo(n.ssid, '', n.wep); return; }
    WIFI.pick = n; $('wifiPassName').textContent = n.ssid; $('wifiPass').value = '';
    $('wifiPassBox').hidden = false; $('wifiList').hidden = true; $('wifiPass').focus();
  }
  function wifiDo(ssid, pass, wep) {
    const ok = Android.wifiConnect(ssid, pass, !!wep);
    $('wifiNow').textContent = ok ? '— جاري الاتصال بـ ' + ssid + '…' : '— تعذّر الاتصال';
    $('wifiPassBox').hidden = true; $('wifiList').hidden = false;
    setTimeout(wifiRefresh, 3000); setTimeout(wifiList, 4000);
  }
  function wifiOpen() {
    $('wifiPassBox').hidden = true; $('wifiList').hidden = false;
    $('wifiDlg').showModal(); wifiRefresh(); Android.wifiScan(); wifiList();
    clearInterval(WIFI.scanT);
    WIFI.scanT = setInterval(() => { if (!$('wifiDlg').open) return clearInterval(WIFI.scanT); wifiRefresh(); if ($('wifiPassBox').hidden) wifiList(); }, 3000);
  }
  if (NATIVE && window.Android && Android.wifiStatus) {
    $('wifiChip').onclick = wifiOpen;
    $('wifiRescan').onclick = () => { Android.wifiScan(); setTimeout(wifiList, 2500); };
    $('wifiSys').onclick = () => Android.openWifiSettings();
    $('wifiOn').onchange = e => { Android.wifiEnable(e.target.checked); setTimeout(() => { wifiRefresh(); Android.wifiScan(); wifiList(); }, 2500); };
    $('wifiAutoChk').onchange = e => Android.setWifiAuto(e.target.checked);
    $('wifiPassOk').onclick = () => { const p = $('wifiPass').value; if (p.length < 8 && !(WIFI.pick && WIFI.pick.wep)) { $('wifiPass').placeholder = 'كلمة المرور 8 أحرف على الأقل'; $('wifiPass').value = ''; return; } wifiDo(WIFI.pick.ssid, p, WIFI.pick.wep); };
    $('wifiPassCancel').onclick = () => { $('wifiPassBox').hidden = true; $('wifiList').hidden = false; };
    wifiRefresh(); setInterval(wifiRefresh, 5000);
  } else { $('wifiChip').hidden = true; $('obdChip').hidden = false; }

  /* ---------- البلوتوث: اسم الهاتف المتصل ---------- */
  function btRefresh() {
    const st = jparse(Android.btPhone(), {}), chip = $('btChip');
    chip.classList.toggle('on', !!st.connected);
    chip.classList.toggle('wait', !st.connected && st.enabled !== false);
    $('btName').textContent = st.connected ? st.name : 'غير متصل';
  }
  if (NATIVE && window.Android && Android.btPhone) {
    $('btChip').onclick = () => Android.openPhoneApp();
    btRefresh(); setInterval(btRefresh, 4000);
  } else $('btChip').hidden = true;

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
    live.obdGear = d.gear || null;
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
  /* ---------- عدّاد نقرات أزرار المقود ----------
     S.swc = { count: [معرّفات], reset: [معرّفات] } — المعرّف 'can:N' من صندوق CAN أو 'key:N' من أندرويد */
  let P = load('presses', { n: 0, by: {} });
  const savePresses = () => localStorage.setItem('presses', JSON.stringify(P));
  S.swc = S.swc || { count: [], reset: [] };
  const SWC_STEPS = [
    { k: 'count', t: 'اضغط زر الأوامر الصوتية 🎙 في المقود' },
    { k: 'count', t: 'اضغط زر ◀ (اليسار) في المقود' },
    { k: 'reset', t: 'اضغط زر إنهاء المكالمة ☎ (للتصفير)' },
  ];
  let swcLearn = -1, swcSeq = 0;
  function addPressBox() {
    if ($('pressBox')) $('pressBox').remove();
    const b = document.createElement('button');
    b.id = 'pressBox'; b.className = 'press-box';
    b.innerHTML = '<span class="pb-lbl">الاستغفار</span><b id="pbNum">0</b><small id="pbSub"></small>';
    let t = null;
    b.addEventListener('pointerdown', () => { t = setTimeout(() => { t = null; startSwcLearn(); }, 700); });
    b.addEventListener('pointerup', () => { if (t) { clearTimeout(t); t = null; } });
    b.addEventListener('pointerleave', () => { if (t) { clearTimeout(t); t = null; } });
    b.addEventListener('contextmenu', e => e.preventDefault());
    $('appsBottom').appendChild(b);
    renderPresses();
  }
  function renderPresses() {
    if (!$('pbNum')) return;
    $('pbNum').textContent = P.n;
    $('pbSub').textContent = swcLearn >= 0 ? SWC_STEPS[swcLearn].t
      : !S.swc.count.length ? 'اضغط مطولاً لتعيين الأزرار' : '';
    $('pressBox').classList.toggle('learn', swcLearn >= 0);
  }
  function startSwcLearn() {
    if (!NATIVE || !Android.keyEvents) { alert('متاح على شاشة السيارة فقط'); return; }
    S.swc = { count: [], reset: [] }; swcLearn = 0; renderPresses();
    $('pbSub').textContent = SWC_STEPS[0].t;
  }
  function onSwc(id) {
    if (swcLearn >= 0) {
      const st = SWC_STEPS[swcLearn];
      if (S.swc.count.includes(id) || S.swc.reset.includes(id)) return;   // نفس الزر مرتين
      S.swc[st.k].push(id); swcLearn++;
      if (swcLearn >= SWC_STEPS.length) { swcLearn = -1; save(); if (S.voice) say('تم تعيين الأزرار'); }
      renderPresses(); return;
    }
    if (S.swc.reset.includes(id)) { P = { n: 0, by: {} }; savePresses(); renderPresses(); return; }
    if (S.swc.count.includes(id)) {
      P.n++; P.by[id] = (P.by[id] || 0) + 1; savePresses(); renderPresses();
      const el = $('pbNum'); if (el) { el.classList.remove('pop'); void el.offsetWidth; el.classList.add('pop'); }
    }
  }
  if (NATIVE && window.Android && Android.keyEvents) {
    try { swcSeq = Android.keySeq(); } catch {}
    setInterval(() => {
      try { JSON.parse(Android.keyEvents(swcSeq)).forEach(([n, id]) => { swcSeq = Math.max(swcSeq, n); onSwc(id); }); } catch {}
    }, 150);
  }

  function renderApps() {
    $('appsTop').innerHTML = ''; $('appsBottom').innerHTML = '';
    setTimeout(addPressBox, 0);
    S.apps.slice(0, 6).forEach((a, i) => {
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
  const fields = { sCar: 'car', sTank: 'tank', sCons: 'cons', sLearn: 'learn', sLowRange: 'lowRange', sLimit: 'limit', sBeep: 'beep', sSpeedCal: 'speedCal', sTheme: 'theme', sAccent: 'accent', sGaugeMax: 'gaugeMax', sWake: 'wake', sDemo: 'demo', sDigits: 'digits', sHijri: 'hijri', sCarColor: 'carColor', sStyle: 'style', sVoice: 'voice' };
  let snapshot;
  $('sCar').innerHTML = Object.entries(CARS).map(([k, c]) => `<option value="${k}">${c.name}</option>`).join('');
  $('sCar').onchange = () => { const P = CARS[$('sCar').value]; if (P) $('sTank').value = P.tank; };
  function openSettings() {
    snapshot = JSON.stringify(S);
    for (const [id, k] of Object.entries(fields)) { const el = $(id); el.type === 'checkbox' ? el.checked = S[k] : el.value = S[k]; }
    $('gmapsRow').hidden = !(NATIVE && Android.gmapsAccess);
    if (NATIVE && Android.gmapsAccess) $('gmapsState').textContent = Android.gmapsAccess() ? 'مفعّلة ✅' : 'غير مفعّلة';
    if (NATIVE && Android.autostart) { $('sAuto').checked = Android.autostart(); $('homeHint').hidden = !Android.isDefaultHome || Android.isDefaultHome(); }
    renderAppsEditor();
    if (NATIVE) { fillAppPicker(); fillObdDevices(); btDiag(); }
    $('settings').showModal();
  }
  $('settings').addEventListener('close', () => {
    // الإلغاء يعيد الإعدادات لكن يحافظ على ربط CAN والتنبيهات (قد تتغير عن بُعد أثناء فتح النافذة)
    if ($('settings').returnValue !== 'save') { S = Object.assign(JSON.parse(snapshot), { canMap: S.canMap, alertsOff: S.alertsOff }); return; }
    const prevCar = S.car;
    for (const [id, k] of Object.entries(fields)) {
      const el = $(id);
      S[k] = el.type === 'checkbox' ? el.checked : el.type === 'number' ? +el.value : el.value;
    }
    S.apps = S.apps.filter(a => a.name && a.target);
    if (S.car !== prevCar) switchCar(prevCar, S.car);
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
    if ($('fuelDlg').returnValue === 'ok') {
      const pct = +$('fuelDlgRange').value;
      // معايرة: المؤشر في العداد = هذه النسبة ← نحسب المسافة عند الخزان الممتلئ
      if (live.canRange != null && pct >= 10) { S.rangeFull = Math.round(live.canRange * 100 / pct); save(); }
      T.fuelL = pct / 100 * S.tank; saveTrip(); render();
    }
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
      const m = d % 30 === 0, a = (d - 90) * Math.PI / 180, r1 = 62, r2 = m ? 55 : 58.5;
      h += `<line class="${m ? 'm' : ''}" x1="${(r1 * Math.cos(a)).toFixed(2)}" y1="${(r1 * Math.sin(a)).toFixed(2)}" x2="${(r2 * Math.cos(a)).toFixed(2)}" y2="${(r2 * Math.sin(a)).toFixed(2)}"/>`;
    }
    [['ش', 0, 'n'], ['ق', 90, ''], ['ج', 180, ''], ['غ', 270, '']].forEach(([t, d, c]) => {
      const a = (d - 90) * Math.PI / 180;
      h += `<text class="${c}" data-x="${(48 * Math.cos(a)).toFixed(2)}" data-y="${(48 * Math.sin(a)).toFixed(2)}" x="${(48 * Math.cos(a)).toFixed(2)}" y="${(48 * Math.sin(a)).toFixed(2)}">${t}</text>`;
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
    mapRotate(roseDeg);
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
    showGmaps(d.gmaps || null);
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
  // القمر الصناعي (Esri) افتراضياً أو خرائط الشوارع (OpenStreetMap) — كلاهما بدون مفتاح
  const SAT = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}';
  const SAT_LBL = 'https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}';
  const STREET = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
  let labels = null;
  // مصادر صور القمر الصناعي (تختلف حداثة الصور من منطقة لأخرى — جرّب أيها أحدث عندك)
  const SATS = {
    sat: { url: SAT, name: 'قمر صناعي: Esri', attr: 'Esri, Maxar, Earthstar', z: 18 },
    clarity: { url: 'https://clarity.maptiles.arcgis.com/arcgis/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', name: 'قمر صناعي: Esri Clarity', attr: 'Esri, Maxar', z: 19 },
    tomsat: { url: 'https://api.tomtom.com/map/1/tile/sat/main/{z}/{x}/{y}.jpg?key=', name: 'قمر صناعي: TomTom', attr: '© TomTom', z: 19, key: true },
  };
  // نمط ليلي لخرائط جوجل
  const GDARK = [
    { elementType: 'geometry', stylers: [{ color: '#1d2330' }] },
    { elementType: 'labels.text.fill', stylers: [{ color: '#9aa4b5' }] },
    { elementType: 'labels.text.stroke', stylers: [{ color: '#151a24' }] },
    { featureType: 'road', elementType: 'geometry', stylers: [{ color: '#333c4d' }] },
    { featureType: 'road.highway', elementType: 'geometry', stylers: [{ color: '#4a5468' }] },
    { featureType: 'water', elementType: 'geometry', stylers: [{ color: '#0e1626' }] },
    { featureType: 'poi', elementType: 'geometry', stylers: [{ color: '#232a38' }] },
  ];
  const MAP_ORDER = ['google', 'ghybrid', 'sat', 'clarity', 'tomsat', 'street'];
  // خرائط جوجل الرسمية (Google Maps JavaScript API) — تحتاج مفتاح API من console.cloud.google.com
  const GMAPS = { google: { type: 'roadmap', name: 'خرائط جوجل' }, ghybrid: { type: 'hybrid', name: 'خرائط جوجل: قمر صناعي' } };
  let gLoad = null;
  function loadGoogle() {
    if (window.google && google.maps) return Promise.resolve();
    if (gLoad) return gLoad;
    gLoad = new Promise((ok, bad) => {
      window.gm_authFailure = () => { mapMsg('مفتاح خرائط جوجل مرفوض — اضغط مطوّلاً على 🗺 لتغييره'); };
      const sc = document.createElement('script');
      sc.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(S.gmapsKey) + '&language=ar&region=OM&loading=async&callback=__gmOk';
      window.__gmOk = () => {
        const g = document.createElement('script'); g.src = 'lib/Leaflet.GoogleMutant.js';
        g.onload = ok; g.onerror = bad; document.head.appendChild(g);
      };
      sc.onerror = () => { gLoad = null; bad(); };
      document.head.appendChild(sc);
    });
    return gLoad;
  }
  function askGoogleKey(msg) {
    const k = (prompt(msg || 'خرائط جوجل الرسمية تحتاج مفتاح API (مجاني ضمن الحد الشهري).\nconsole.cloud.google.com ← فعّل «Maps JavaScript API» ← Credentials ← Create API key\nالصق المفتاح هنا:') || '').trim();
    if (!k) return false;
    if (/^(حذف|delete)$/i.test(k)) { S.gmapsKey = ''; save(); return false; }
    if (!/^AIza[A-Za-z0-9_-]{30,40}$/.test(k)) { alert('المفتاح غير صحيح (يبدأ بـ AIza)'); return false; }
    S.gmapsKey = k; gLoad = null; save(); return true;
  }
  function setMapTheme(light) {
    if (!map) return;
    if (light != null) mapLight = light;
    if (S.mapType == null && S.gmapsKey) S.mapType = 'google';
    if (!MAP_ORDER.includes(S.mapType) || (S.mapType === 'tomsat' && !S.tomtomKey) || (GMAPS[S.mapType] && !S.gmapsKey)) S.mapType = 'sat';
    const gm = GMAPS[S.mapType];
    if (gm) {
      const want = 'g' + S.mapType + S.gmapsKey + (mapLight ? 'L' : 'D');
      if (tiles && tiles._kind === want) return;
      loadGoogle().then(() => {
        if (GMAPS[S.mapType] !== gm) return;   // غيّر المستخدم النوع أثناء التحميل
        if (tiles) map.removeLayer(tiles);
        if (labels) { map.removeLayer(labels); labels = null; }
        $('map').classList.remove('dark');
        tiles = L.gridLayer.googleMutant({ type: gm.type, maxZoom: 21, styles: mapLight ? [] : GDARK }).addTo(map);
        tiles._kind = want; tileOk = true; if (!mapToastOn) mapMsg();
        $('mapAttr').textContent = '© Google';
        $('btnMapType').textContent = '🗺';
        setTraffic();
      }).catch(() => mapMsg('تعذر تحميل خرائط جوجل — تأكد من الإنترنت'));
      return;
    }
    const src = SATS[S.mapType], sat = !!src;
    $('map').classList.toggle('dark', !sat && !mapLight);
    $('btnMapType').textContent = sat ? '🗺' : '🛰';
    const want = S.mapType + (src && src.key ? S.tomtomKey : '');
    if (tiles && tiles._kind === want) return;
    if (tiles) map.removeLayer(tiles);
    if (labels) { map.removeLayer(labels); labels = null; }
    const url = sat ? src.url + (src.key ? encodeURIComponent(S.tomtomKey || '') : '') : STREET;
    tiles = L.tileLayer(url, { maxZoom: 19, maxNativeZoom: sat ? src.z : 19, attribution: sat ? src.attr : '© OpenStreetMap contributors' }).addTo(map);
    tiles._kind = want;
    $('mapAttr').textContent = sat ? src.attr : '© OpenStreetMap';
    if (sat) labels = L.tileLayer(SAT_LBL, { maxZoom: 19, maxNativeZoom: 18, opacity: .9 }).addTo(map);
    tiles.on('tileload', () => { if (!tileOk) { tileOk = true; if (!mapToastOn) mapMsg(); } });
    tiles.on('tileerror', () => { if (!tileOk) mapMsg('الخريطة تحتاج إنترنت'); });
  }
  // حركة المرور المباشرة (TomTom Traffic Flow) — تحتاج مفتاحاً مجانياً من developer.tomtom.com
  let traffic = null, gTraffic = null;
  const TRAFFIC = 'https://api.tomtom.com/traffic/map/4/tile/flow/relative0/{z}/{x}/{y}.png?tileSize=256&key=';
  function setTraffic() {
    if (!map) return;
    const gOn = !!GMAPS[S.mapType] && tiles && tiles.addGoogleLayer;
    if (gTraffic && tiles !== gTraffic) gTraffic = null;
    if (gOn) {
      if (traffic) { map.removeLayer(traffic); traffic = null; }
      const want = !!S.traffic;
      $('btnTraffic').classList.toggle('on', want);
      if (want && gTraffic !== tiles) { tiles.addGoogleLayer('TrafficLayer'); gTraffic = tiles; }
      else if (!want && gTraffic === tiles) { tiles.removeGoogleLayer('TrafficLayer'); gTraffic = null; }
      return;
    }
    const on = !!S.traffic && !!S.tomtomKey;
    $('btnTraffic').classList.toggle('on', on);
    if (traffic) { map.removeLayer(traffic); traffic = null; }
    if (!on) return;
    traffic = L.tileLayer(TRAFFIC + encodeURIComponent(S.tomtomKey) + '&t=' + Math.floor(Date.now() / 120000), { maxZoom: 19, maxNativeZoom: 18, opacity: .9, zIndex: 5 }).addTo(map);
    let errs = 0;
    traffic.on('tileerror', () => { if (++errs === 4) mapMsg('تعذر تحميل حركة المرور — تأكد من مفتاح TomTom'); });
    traffic.on('tileload', () => { if ($('mapMsg').textContent.includes('TomTom')) mapMsg(); });
  }
  setInterval(() => { if (traffic) traffic.setUrl(TRAFFIC + encodeURIComponent(S.tomtomKey) + '&t=' + Math.floor(Date.now() / 120000)); }, 120000); // تحديث كل دقيقتين
  $('btnTraffic').onclick = () => {
    if (GMAPS[S.mapType] && S.gmapsKey) { S.traffic = !S.traffic; save(); return setTraffic(); }  // حركة المرور من جوجل
    if (!S.tomtomKey) {
      const k = (prompt('حركة المرور المباشرة تحتاج مفتاحاً مجانياً من TomTom.\nسجّل في developer.tomtom.com ← My Dashboard ← انسخ API Key والصقه هنا:') || '').trim();
      if (!/^[A-Za-z0-9_-]{16,64}$/.test(k)) { if (k) alert('المفتاح غير صحيح'); return; }
      S.tomtomKey = k; S.traffic = true;
    } else S.traffic = !S.traffic;
    save(); setTraffic();
  };
  $('btnTraffic').oncontextmenu = e => { // ضغط مطوّل: تغيير أو حذف المفتاح
    e.preventDefault();
    const has = !!S.tomtomKey, mask = has ? '••••••' + S.tomtomKey.slice(-4) : 'لا يوجد';
    const k = prompt(`مفتاح TomTom المحفوظ: ${mask}\nالصق مفتاحاً جديداً لتغييره، أو اكتب «حذف» لحذفه، أو اضغط إلغاء:`, '');
    if (k == null || !k.trim()) return;
    if (/^(حذف|delete)$/i.test(k.trim())) { if (!confirm('حذف مفتاح TomTom؟')) return; S.tomtomKey = ''; S.traffic = false; }
    else if (/^[A-Za-z0-9_-]{16,64}$/.test(k.trim())) { S.tomtomKey = k.trim(); S.traffic = true; }
    else return alert('المفتاح غير صحيح');
    save(); setTraffic(); setMapTheme();
  };
  // تقريب تلقائي حسب السرعة (+/− تضيف فرقاً يُحفظ)
  let lastAutoZ = null;
  const autoZoom = () => {
    const v = live.speed || 0, base = v < 30 ? 18 : v < 60 ? 17.5 : v < 90 ? 17 : 16.5;
    return Math.max(13, Math.min(19, base + (S.zoomAdj || 0)));
  };
  function mapMsg(t) { $('mapMsg').textContent = t || ''; $('mapMsg').hidden = !t; }
  function initMap() {
    if (!window.L) { mapMsg('تعذر تحميل الخريطة'); return; }
    let last = null; try { last = JSON.parse(localStorage.getItem('lastPos')); } catch (e) {} if (!last || last.lat == null) last = null;
    sizeMapRot();
    map = L.map('map', { zoomControl: false, attributionControl: false, zoomSnap: 0.5 }).setView(last ? [last.lat, last.lon] : [23.59, 58.41], last ? autoZoom() : 11);
    setMapTheme(document.body.classList.contains('light')); setTraffic();
    carMk = L.marker(last ? [last.lat, last.lon] : [0, 0], { icon: L.divIcon({ className: 'car-dot', html: '<i></i>', iconSize: [36, 36], iconAnchor: [18, 18] }), interactive: false });
    if (last) carMk.addTo(map);
    map.on('dragstart', () => { follow = false; followAt = Date.now(); });
    window.addEventListener('resize', () => { sizeMapRot(); map.invalidateSize(); });
    if (!last) mapMsg('جاري تحديد الموقع…');
    setTimeout(() => map.invalidateSize(), 300);
  }
  // الخريطة تدور مع اتجاه السير (السهم دائماً للأعلى): الحاوية أكبر من البطاقة (بطول القطر) وتُدار بـ CSS
  let mapRotDeg = 0;
  function sizeMapRot() {
    const c = $('navCard').getBoundingClientRect(), d = Math.ceil(Math.hypot(c.width, c.height)) + 4;
    Object.assign($('mapRot').style, { width: d + 'px', height: d + 'px', left: (c.width - d) / 2 + 'px', top: (c.height - d) / 2 + 'px' });
  }
  const headUp = () => S.headUp !== false && follow;
  // مركز الخريطة أمام السيارة قليلاً لتظهر الطريق أمامك والسيارة في الثلث السفلي
  function aheadOf(ll) {
    if (!headUp() || live.heading == null) return ll;
    const h = live.heading * Math.PI / 180, d = $('navCard').clientHeight * 0.22;
    const pt = map.project(ll).add([Math.sin(h) * d, -Math.cos(h) * d]);
    return map.unproject(pt);
  }
  function mapRotate(deg) {
    if (!map) return;
    const target = headUp() ? -deg : 0;
    const diff = ((target - mapRotDeg) % 360 + 540) % 360 - 180;
    if (Math.abs(diff) > 0.05) {
      mapRotDeg = headUp() && Math.abs(diff) < 20 ? target : mapRotDeg + diff * 0.12; // انتقال ناعم عند التبديل
      $('mapRot').style.transform = `rotate(${mapRotDeg.toFixed(2)}deg)`;
    }
    // السهم يشير لاتجاه السير الحقيقي داخل الخريطة؛ مع دورانها يظهر للأعلى
    const el = carMk && carMk.getElement(); if (el) el.firstChild.style.transform = `rotate(${deg.toFixed(1)}deg)`;
  }
  // تحويل نقطة لمس على الخريطة المُدارة إلى إحداثيات
  function touchLatLng(x, y) {
    const r = $('navCard').getBoundingClientRect(), a = -mapRotDeg * Math.PI / 180;
    const dx = x - (r.left + r.width / 2), dy = y - (r.top + r.height / 2);
    const sz = map.getSize();
    return map.containerPointToLatLng([sz.x / 2 + dx * Math.cos(a) - dy * Math.sin(a), sz.y / 2 + dx * Math.sin(a) + dy * Math.cos(a)]);
  }
  $('btnHeadUp').onclick = () => { S.headUp = S.headUp === false; save(); $('btnHeadUp').textContent = S.headUp === false ? 'N' : '⬆'; follow = true; };
  $('btnHeadUp').textContent = S.headUp === false ? 'N' : '⬆';
  let lastPosSave = 0;
  function updateMap() {
    if (!map || live.lat == null) return;
    const ll = [live.lat, live.lon];
    if (!map.hasLayer(carMk)) { carMk.addTo(map); map.setView(ll, autoZoom()); if (tileOk) mapMsg(); else if ($('mapMsg').textContent.startsWith('جاري')) mapMsg(); }
    carMk.setLatLng(ll);
    if (!follow && Date.now() - followAt > 15000) follow = true;
    if (follow) {
      const z = autoZoom();
      if (Math.abs(map.getZoom() - z) >= 0.5 && (lastAutoZ == null || Math.abs(z - lastAutoZ) >= 0.5 || Date.now() - followAt > 15000)) { lastAutoZ = z; map.setZoom(z, { animate: true }); }
      map.panTo(aheadOf(ll), { animate: true, duration: 0.6 });
    }
    navTick();
    if (Date.now() - lastPosSave > 60000) { lastPosSave = Date.now(); localStorage.setItem('lastPos', JSON.stringify({ lat: live.lat, lon: live.lon })); }
  }
  let mapToast = null, mapToastOn = false;
  $('btnMapType').onclick = () => {
    let i = MAP_ORDER.indexOf(S.mapType || 'sat');
    if (!S.gmapsKey && !S.gmapsSkip && !GMAPS[S.mapType]) {   // أول مرة: عرض إضافة خرائط جوجل
      if (askGoogleKey()) { S.mapType = 'google'; save(); tileOk = false; return setMapTheme(); }
      S.gmapsSkip = true; save();
    }
    do { i = (i + 1) % MAP_ORDER.length; } while ((MAP_ORDER[i] === 'tomsat' && !S.tomtomKey) || (GMAPS[MAP_ORDER[i]] && !S.gmapsKey));
    S.mapType = MAP_ORDER[i]; save(); tileOk = false; setMapTheme();
    mapMsg((SATS[S.mapType] || GMAPS[S.mapType] || { name: 'خريطة الشوارع' }).name);
    mapToastOn = true; clearTimeout(mapToast); mapToast = setTimeout(() => { mapToastOn = false; if (tileOk) mapMsg(); }, 2500);
  };
  $('btnMapType').oncontextmenu = e => {   // ضغط مطوّل: إضافة/تغيير/حذف مفتاح خرائط جوجل
    e.preventDefault();
    const mask = S.gmapsKey ? '••••••' + S.gmapsKey.slice(-4) : 'لا يوجد';
    if (askGoogleKey(`مفتاح خرائط جوجل المحفوظ: ${mask}\nالصق مفتاحاً جديداً، أو اكتب «حذف» لحذفه:`)) S.mapType = 'google';
    else if (!S.gmapsKey && GMAPS[S.mapType]) S.mapType = 'sat';
    save(); tileOk = false; if (tiles) { tiles._kind = ''; } setMapTheme();
  };
  const zoomBy = d => { if (!map) return; if (follow) { S.zoomAdj = Math.max(-4, Math.min(2, (S.zoomAdj || 0) + d)); save(); map.setZoom(autoZoom()); } else map.setZoom(map.getZoom() + d); };
  $('btnZoomIn').onclick = () => zoomBy(1);
  $('btnZoomOut').onclick = () => zoomBy(-1);
  $('btnRecenter').onclick = () => { follow = true; if (map && live.lat != null) map.setView([live.lat, live.lon], autoZoom()); };
  const MAPS = 'com.google.android.apps.maps';
  $('btnNavMaps').onclick = () => {
    if (NATIVE && Android.gmapsAccess && !Android.gmapsAccess() && !S.gmapsAsked) {
      S.gmapsAsked = true; save();
      if (confirm('تريد أن تظهر إرشادات خرائط جوجل (المنعطف القادم والمسافة ووقت الوصول) داخل اللانشر؟\nاسمح لـ«لانشر السيارة» في الصفحة التالية.')) return Android.openNotifAccess();
    }
    if (!nav) return launch(MAPS);
    const q = nav.dest.lat + ',' + nav.dest.lon;
    launch(NATIVE ? `intent:google.navigation:q=${q}#Intent;package=${MAPS};end` : `https://www.google.com/maps/dir/?api=1&destination=${q}&travelmode=driving`);
  };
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
      startNav({ lat: S.home.lat, lon: S.home.lon, name: 'المنزل' });
    };
  })();
  initMap();

  /* ---------- الملاحة داخل اللانشر (OSRM + Nominatim) مع إرشاد صوتي عربي ---------- */
  let nav = null, routeLine = null, destMk = null, offCount = 0, lastReroute = 0;
  const ORD = ['الأول', 'الثاني', 'الثالث', 'الرابع', 'الخامس', 'السادس', 'السابع', 'الثامن'];
  const DIR_TXT = { right: 'انعطف يميناً', left: 'انعطف يساراً', 'slight right': 'انحرف قليلاً لليمين', 'slight left': 'انحرف قليلاً لليسار',
    'sharp right': 'انعطف بحدة لليمين', 'sharp left': 'انعطف بحدة لليسار', straight: 'استمر للأمام', uturn: 'استدر للخلف' };
  const DIR_ARROW = { right: '↱', left: '↰', 'slight right': '↗', 'slight left': '↖', 'sharp right': '⤷', 'sharp left': '⤶', straight: '↑', uturn: '⤺' };
  const fmtDist = m => m >= 1000 ? (m / 1000).toFixed(m >= 10000 ? 0 : 1) + ' كم' : (Math.max(10, Math.round(m / 10) * 10)) + ' م';
  const sayDist = m => m >= 1000 ? (m / 1000).toFixed(1).replace('.0', '') + ' كيلومتر' : (Math.round(m / 50) * 50 || 50) + ' متر';
  function instr(st) {
    const m = st.maneuver, mod = m.modifier || 'straight', name = st.name ? ' إلى ' + st.name : '';
    switch (m.type) {
      case 'depart': return 'انطلق' + (st.name ? ' على ' + st.name : '');
      case 'arrive': return 'وصلت إلى وجهتك';
      case 'roundabout': case 'rotary': case 'roundabout turn':
        return 'في الدوار اخرج من المخرج ' + (ORD[(m.exit || 1) - 1] || m.exit) + name;
      case 'exit roundabout': case 'exit rotary': return 'اخرج من الدوار' + name;
      case 'fork': return 'عند التفرع الزم ' + (/left/.test(mod) ? 'اليسار' : 'اليمين') + name;
      case 'merge': return 'اندمج ' + (/left/.test(mod) ? 'يساراً' : 'يميناً') + name;
      case 'on ramp': return 'خذ المنحدر ' + (/left/.test(mod) ? 'يساراً' : 'يميناً') + name;
      case 'off ramp': return 'خذ المخرج ' + (/left/.test(mod) ? 'يساراً' : 'يميناً') + name;
      case 'end of road': return 'في نهاية الطريق ' + (DIR_TXT[mod] || 'انعطف') + name;
      case 'continue': case 'new name': return (mod === 'straight' ? 'استمر' : DIR_TXT[mod] || 'استمر') + name;
      default: return (DIR_TXT[mod] || 'استمر') + name;
    }
  }
  const arrowOf = st => /roundabout|rotary/.test(st.maneuver.type) ? '⟳' : st.maneuver.type === 'arrive' ? '🏁' : DIR_ARROW[st.maneuver.modifier || 'straight'] || '↑';
  const llDist = (a, b) => hav({ lat: a[0], lon: a[1] }, { lat: b[0], lon: b[1] }) * 1000;
  function distToRoute(p) {
    // أقرب مسافة تقريبية من الموقع إلى خط المسار (بالمتر)
    let best = 1e9; const c = nav.coords, k = Math.cos(p[0] * Math.PI / 180);
    for (let i = Math.max(0, nav.near - 30); i < Math.min(c.length - 1, nav.near + 200); i++) {
      const ax = c[i][1] * k, ay = c[i][0], bx = c[i + 1][1] * k, by = c[i + 1][0], px = p[1] * k, py = p[0];
      const dx = bx - ax, dy = by - ay, L2 = dx * dx + dy * dy || 1e-12;
      const t = Math.max(0, Math.min(1, ((px - ax) * dx + (py - ay) * dy) / L2));
      const d = Math.hypot(px - ax - t * dx, py - ay - t * dy) * 111320;
      if (d < best) { best = d; nav.near = i; }
    }
    return best;
  }
  async function route(from, dest) {
    const u = `https://router.project-osrm.org/route/v1/driving/${from[1]},${from[0]};${dest.lon},${dest.lat}?overview=full&geometries=geojson&steps=true`;
    const r = await fetch(u); const j = await r.json();
    if (j.code !== 'Ok' || !j.routes.length) throw new Error(j.message || 'لا يوجد مسار');
    return j.routes[0];
  }
  async function startNav(dest, quiet) {
    if (live.lat == null) return alert('انتظر تحديد الموقع أولاً');
    gmOn = false; gmV = -1; $('navTurn').classList.remove('gmaps'); $('navGIcon').hidden = true; $('navArrow').hidden = false; $('navSub').hidden = true;
    mapMsg('جاري حساب المسار…');
    try {
      const rt = await route([live.lat, live.lon], dest);
      nav = { dest, rt, steps: rt.legs[0].steps, i: 1, said: {}, near: 0, coords: rt.geometry.coordinates.map(c => [c[1], c[0]]) };
      if (routeLine) map.removeLayer(routeLine);
      routeLine = L.polyline(nav.coords, { color: getComputedStyle(document.body).getPropertyValue('--ac').trim() || '#18e0c4', weight: 7, opacity: .9 }).addTo(map);
      if (destMk) map.removeLayer(destMk);
      destMk = L.marker([dest.lat, dest.lon], { icon: L.divIcon({ className: 'dest-dot', html: '🏁', iconSize: [30, 30], iconAnchor: [6, 28] }) }).addTo(map);
      if (!quiet) { map.fitBounds(routeLine.getBounds(), { padding: [40, 40] }); follow = false; followAt = Date.now() - 9000; }
      mapMsg();
      $('navSearch').hidden = true; $('navTurn').hidden = false; $('btnNavStop').hidden = false; $('navEta').hidden = false; $('btnNavHome').hidden = true;
      if (!quiet) say('بدأت الملاحة إلى ' + (dest.name || 'الوجهة') + '، المسافة ' + sayDist(rt.distance));
      navTick();
    } catch (e) { mapMsg(); alert('تعذر حساب المسار: ' + e.message + '\n(يحتاج إنترنت)'); }
  }
  function stopNav(arrived) {
    if (arrived) say('وصلت إلى وجهتك', 'arrived');
    nav = null; gmV = -1;
    if (routeLine) { map.removeLayer(routeLine); routeLine = null; }
    if (destMk) { map.removeLayer(destMk); destMk = null; }
    $('navSearch').hidden = false; $('navTurn').hidden = true; $('btnNavStop').hidden = true; $('navEta').hidden = true; $('btnNavHome').hidden = false;
  }
  function navTick() {
    if (!nav || live.lat == null) return;
    const p = [live.lat, live.lon];
    if (llDist(p, [nav.dest.lat, nav.dest.lon]) < 35) return stopNav(true);
    // تقدم الخطوات: إذا اقتربنا من مناورة الخطوة الحالية ننتقل للتالية
    let st = nav.steps[nav.i];
    while (st && llDist(p, [st.maneuver.location[1], st.maneuver.location[0]]) < 22 && nav.i < nav.steps.length - 1) { nav.i++; st = nav.steps[nav.i]; }
    if (!st) return;
    const d = llDist(p, [st.maneuver.location[1], st.maneuver.location[0]]);
    const text = instr(st);
    $('navArrow').textContent = arrowOf(st); $('navInstr').textContent = text; $('navDist').textContent = fmtDist(d);
    // المتبقي
    let rem = d; for (let k = nav.i; k < nav.steps.length; k++) rem += nav.steps[k].distance;
    rem -= nav.steps[nav.i].distance;
    rem = Math.max(d, rem);
    const sec = rem / Math.max(nav.rt.distance / nav.rt.duration, 5), eta = new Date(Date.now() + sec * 1000);
    $('navEta').textContent = fmtDist(rem) + ' • ' + Math.round(sec / 60) + ' د • ' + eta.toLocaleTimeString('ar-u-nu-' + (S.digits === 'latn' ? 'latn' : 'arab'), { hour: 'numeric', minute: '2-digit' });
    // الإرشاد الصوتي: مرة مبكرة ومرة عند الاقتراب
    const key = nav.i, sp = Math.max(live.speed || 0, 20);
    const early = Math.min(800, Math.max(250, sp * 8)), now = Math.max(60, sp * 2);
    if (!nav.said[key + 'a'] && d <= early && d > now * 1.5) { nav.said[key + 'a'] = 1; say('بعد ' + sayDist(d) + '، ' + text); }
    if (!nav.said[key + 'b'] && d <= now) { nav.said[key + 'b'] = 1; nav.said[key + 'a'] = 1; say(text); }
    // الخروج عن المسار: إعادة الحساب
    if (distToRoute(p) > 60) offCount++; else offCount = 0;
    if (offCount >= 4 && Date.now() - lastReroute > 20000) { lastReroute = Date.now(); offCount = 0; say('جاري إعادة حساب المسار', 'reroute'); startNav(nav.dest, true); }
  }
 // إرشادات خرائط جوجل (من إشعار الملاحة) تظهر هنا عندما لا تعمل ملاحة اللانشر
  let gmV = -1, gmIcon = -1, gmOn = false;
  function showGmaps(g) {
    if (nav) return;
    if (!g) { if (gmOn) { gmOn = false; $('navTurn').hidden = true; $('navTurn').classList.remove('gmaps'); $('navSub').hidden = true; $('navSearch').hidden = false; } return; }
    if (g.v === gmV) return; gmV = g.v;
    gmOn = true;
    $('navTurn').hidden = false; $('navTurn').classList.add('gmaps'); $('navSearch').hidden = true;
    if (g.ih !== gmIcon && NATIVE && Android.gmapsIcon) { gmIcon = g.ih; const u = Android.gmapsIcon(); $('navGIcon').src = u; $('navGIcon').hidden = !u; }
    $('navArrow').hidden = !$('navGIcon').hidden;
    $('navDist').textContent = g.t || ''; $('navInstr').textContent = g.x || '';
    $('navSub').textContent = g.s ? '🧭 خرائط جوجل • ' + g.s : '🧭 خرائط جوجل'; $('navSub').hidden = false;
  }
  $('btnGmapsAccess').onclick = () => NATIVE && Android.openNotifAccess && Android.openNotifAccess();
  $('btnNavStop').onclick = () => { if (confirm('إنهاء الملاحة؟')) stopNav(); };
  // البحث
  let searchT = null;
  async function search(q) {
    const box = $('navResults');
    if (q.trim().length < 2) { box.hidden = true; return; }
    const show = items => {
      box.innerHTML = '';
      if (!items.length) { box.innerHTML = '<div class="nr-empty">لا توجد نتائج</div>'; box.hidden = false; return; }
      items.forEach(x => {
        const b = document.createElement('button'); b.type = 'button';
        const dist = live.lat != null ? ' • ' + fmtDist(llDist([live.lat, live.lon], [x.lat, x.lon])) : '';
        b.innerHTML = '<b></b><small></small>';
        b.firstChild.textContent = x.name; b.lastChild.textContent = x.addr + dist;
        b.onclick = () => { box.hidden = true; $('navQ').value = ''; $('navQ').blur(); startNav({ lat: x.lat, lon: x.lon, name: x.name }); };
        box.appendChild(b);
      });
      box.hidden = false;
    };
    // TomTom أولاً (أدق في عُمان والخليج) بنفس مفتاح حركة المرور، ثم OpenStreetMap
    if (S.tomtomKey) try {
      const pos = live.lat != null ? `&lat=${live.lat}&lon=${live.lon}&radius=150000` : '';
      const r = await fetch(`https://api.tomtom.com/search/2/search/${encodeURIComponent(q.trim())}.json?key=${encodeURIComponent(S.tomtomKey)}&limit=8&language=ar&countrySet=OM,AE,SA,QA,BH,KW${pos}`);
      const j = await r.json();
      const items = (j.results || []).map(x => ({ lat: x.position.lat, lon: x.position.lon,
        name: (x.poi && x.poi.name) || (x.address && (x.address.streetName || x.address.municipality)) || q,
        addr: x.address ? [x.address.municipalitySubdivision, x.address.municipality].filter(Boolean).join('، ') : '' }));
      if (items.length) return show(items);
    } catch (e) {}
    const near = live.lat != null ? `&viewbox=${live.lon - 1},${live.lat + 1},${live.lon + 1},${live.lat - 1}` : '';
    try {
      const r = await fetch(`https://nominatim.openstreetmap.org/search?format=jsonv2&limit=6&accept-language=ar&q=${encodeURIComponent(q)}${near}`);
      const j = await r.json();
      show(j.map(x => ({ lat: +x.lat, lon: +x.lon, name: x.name || x.display_name.split(',')[0], addr: x.display_name.split(',').slice(1, 3).join('،') })));
    } catch (e) { box.innerHTML = '<div class="nr-empty">البحث يحتاج إنترنت</div>'; box.hidden = false; }
  }
  $('navQ').addEventListener('input', () => { clearTimeout(searchT); searchT = setTimeout(() => search($('navQ').value), 900); });
  $('navQ').addEventListener('keydown', e => { if (e.key === 'Enter') { clearTimeout(searchT); search($('navQ').value); } });
  $('navQ').addEventListener('blur', () => setTimeout(() => { if (document.activeElement !== $('navQ')) $('navResults').hidden = true; }, 300));
  $('map').addEventListener('contextmenu', e => {
    e.preventDefault(); e.stopPropagation();
    if (!map) return;
    const ll = touchLatLng(e.clientX, e.clientY);
    if (confirm('الملاحة إلى هذا المكان؟')) startNav({ lat: ll.lat, lon: ll.lng, name: 'النقطة المحددة' });
  }, true);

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
  // مقاطع صوتية مسجّلة بصوت طبيعي (ElevenLabs) في web/sounds — تُستخدم بدل النطق الآلي
  const CLIPS = ['door_fl', 'door_fr', 'door_rl', 'door_rr', 'trunk', 'hood', 'belt_d', 'belt_p', 'handbrake', 'speed', 'fuel', 'heat', 'arrived', 'reroute'];
  let clipAudio = null;
  function playClip(id) {
    if (!CLIPS.includes(id)) return false;
    if (NATIVE && Android.playClip) { try { return Android.playClip(id); } catch (e) { return false; } }
    try { clipAudio = new Audio('sounds/' + id + '.mp3'); clipAudio.play().catch(() => {}); return true; } catch (e) { return false; }
  }
  function say(text, clip) {
    if (!S.voice) return;
    if (clip && playClip(clip)) return;
    if (NATIVE && Android.speak) { Android.speak(text); return; }
    try { const u = new SpeechSynthesisUtterance(text); u.lang = 'ar-SA'; speechSynthesis.speak(u); } catch (e) { beep(); }
  }
  const enabled = id => !(S.alertsOff || {})[id];
  /** تنبيه مع تكرار كل every ms طالما الحالة قائمة */
  function alertIf(id, on, text, every) {
    if (!on) { wasOn[id] = false; return; }
    const now = Date.now();
    if (!wasOn[id] || (every && now - (lastSaid[id] || 0) > every)) { if (enabled(id)) say(text, id); lastSaid[id] = now; }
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
    if (range <= S.lowRange && !fuelWarned) { fuelWarned = true; if (enabled('fuel')) say('الوقود منخفض، المسافة المتبقية ' + Math.round(range) + ' كيلومتر', 'fuel'); }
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
  $('btnVoiceTest').onclick = () => { const o = S.voice; S.voice = true; say('باب الراكب الأمامي مفتوح', 'door_fr'); S.voice = o; setTimeout(renderAlertList, 1500); };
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
  // منتقي الصور الداخلي (الشاشة لا تحتوي تطبيقاً لاختيار الصور)
  function saveBgImage(k, url) {
    try { localStorage.setItem('bgimg_' + k, url); BG[k] = 'img'; saveBg(); applyBg(); renderBgEditor(); }
    catch (e) { alert('الصورة كبيرة جداً، جرّب صورة أصغر'); }
  }
  let imgFor = null;
  function pickBgImage(k) {
    if (!NATIVE || !Android.listImages) return pickBgFile(k);
    imgFor = k;
    const r = JSON.parse(Android.listImages());
    if (!r.perm) { window.onImgPerm = ok => ok ? pickBgImage(k) : alert('يجب السماح بالوصول للصور'); return; }
    const g = $('imgGrid'); g.innerHTML = '';
    const items = r.items || [];
    $('imgInfo').textContent = items.length ? `(${items.length})` : '';
    if (!items.length) g.innerHTML = '<p class="muted">لا توجد صور. انسخ صوراً إلى ذاكرة الشاشة (مجلد Pictures أو Download) أو أدخل فلاشة USB فيها صور.</p>';
    const queue = [];
    items.forEach(it => {
      const b = document.createElement('button'); b.type = 'button'; b.className = 'img-tile';
      b.innerHTML = (it.usb ? '<i>USB</i>' : '') + '<img alt="">';
      b.onclick = () => {
        b.classList.add('busy');
        setTimeout(() => {
          const url = Android.loadImage(it.p, 1280);
          $('imgDlg').close();
          if (url) saveBgImage(imgFor, url); else alert('تعذر فتح الصورة');
        }, 30);
      };
      g.appendChild(b); queue.push([b.lastChild, it.p]);
    });
    $('imgDlg').showModal();
    const next = () => { // تحميل المصغرات واحدة تلو الأخرى حتى لا تتجمد الشاشة
      if (!$('imgDlg').open || !queue.length) return;
      const [img, p] = queue.shift(); img.src = Android.loadImage(p, 200) || ''; setTimeout(next, 15);
    };
    setTimeout(next, 50);
  }
  if ($('sAuto')) $('sAuto').onchange = () => NATIVE && Android.setAutostart && Android.setAutostart($('sAuto').checked);
  if ($('btnHomeSet')) $('btnHomeSet').onclick = () => NATIVE && Android.openHomeSettings();
  $('imgOther').onclick = () => { $('imgDlg').close(); pickBgFile(imgFor); };
  function pickBgFile(k) {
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
          saveBgImage(k, c.toDataURL('image/jpeg', 0.82));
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
          settings: { ...S, apps: undefined, tomtomKey: S.tomtomKey ? 'set' : '', gmapsKey: S.gmapsKey ? 'set' : '' }, trip: T,   // لا تُرسل المفاتيح أبداً (التقارير عامة)
          live: { speed: live.speed, src: live.src, rpm: live.rpm, coolant: live.coolant, canRange: live.canRange, odo: live.odo, econ: live.econ, obdOn: live.obdOn, obdFuel: live.obdFuel },
          range: $('range') ? $('range').textContent : null, note: $('rangeNote') ? $('rangeNote').textContent : null,
          screen: innerWidth + 'x' + innerHeight
        }));
      } catch (e) {}
    }, 5000);
  }

  /* ---------- تعلّم ناقل الحركة (الجير) من CAN ---------- */
  // المستخدم يضع الجير على كل وضع ويضغط «تم»، فنأخذ لقطات من كل قيم CAN
  // ونبحث عن بايت ثابت داخل كل وضع ومختلف بين الأوضاع
  const GEAR_STEPS = ['P', 'R', 'N', 'D', 'S'];
  let gearLearn = null;
  function canSnap() {
    const o = {};
    try {
      JSON.parse(Android.canDump()).values.forEach(({ k, v }) => {
        const a = (String(v).split('  ')[0].match(/-?\d+/g) || []).map(Number);
        if (a.length && a.length <= 40) o[k] = a;
      });
    } catch (e) {}
    return o;
  }
  function gearDlgShow() {
    const st = gearLearn.step, g = GEAR_STEPS[st];
    $('gearLearnTxt').innerHTML = st < GEAR_STEPS.length
      ? `الخطوة ${st + 1} من ${GEAR_STEPS.length}: ضع الجير على <b class="gl-big">${g}</b>${g === 'S' ? ' (وضع سبورت — اسحب العصا يساراً من D)' : ''} ثم اضغط «تم»`
      : '';
    $('gearLearnOk').disabled = false;
  }
  function startGearLearn() {
    if (!NATIVE || !Android.canDump) { alert('متاح على شاشة السيارة فقط'); return; }
    gearLearn = { step: 0, snaps: [] };
    $('gearLearnRes').textContent = 'السيارة واقفة، المحرك يعمل، وقدمك على الفرامل.';
    gearDlgShow(); $('gearDlg').showModal();
  }
  async function gearLearnStep() {
    $('gearLearnOk').disabled = true; $('gearLearnRes').textContent = 'جاري القراءة…';
    const samples = [];
    for (let i = 0; i < 5; i++) { samples.push(canSnap()); await new Promise(r => setTimeout(r, 400)); }
    gearLearn.snaps.push(samples); gearLearn.step++;
    if (gearLearn.step < GEAR_STEPS.length) { $('gearLearnRes').textContent = '✓ تم'; gearDlgShow(); return; }
    gearLearnFinish();
  }
  function gearLearnFinish() {
    // لكل مفتاح/بايت: قيمة ثابتة داخل كل وضع
    const per = gearLearn.snaps.map(samples => {
      const m = {};
      const keys = Object.keys(samples[0] || {});
      keys.forEach(k => (samples[0][k] || []).forEach((_, i) => {
        const vals = samples.map(s => (s[k] || [])[i]);
        if (vals.every(v => v === vals[0] && v != null)) m[k + '#' + i] = vals[0];
      }));
      return m;
    });
    const cands = [];
    Object.keys(per[0]).forEach(id => {
      const v = per.map(m => m[id]);
      if (v.some(x => x == null)) return;
      const prnd = v.slice(0, 4);
      if (new Set(prnd).size < 4) return;             // P R N D يجب أن تختلف
      let score = new Set(v).size === 5 ? 10 : 0;      // S مختلف عن D أفضل
      if (/^7:2\d{3}#/.test(id)) score += 3;           // إطار خام من الصندوق
      if (v.every(x => x >= 0 && x < 16)) score += 5;  // قيم صغيرة تشبه أوضاع الجير
      if (/^7:(57|2033)#/.test(id)) score -= 20;       // الدوران/الاستهلاك ليست جيراً
      cands.push({ id, v, score });
    });
    cands.sort((a, b) => b.score - a.score);
    if (!cands.length) {
      $('gearLearnRes').textContent = '✗ لم أجد إشارة الجير في بيانات الصندوق. سيبقى الجير تقديرياً (R من إشارة الرجوع و D عند الحركة).';
      $('gearLearnTxt').textContent = ''; gearLearn = null;
      return;
    }
    const c = cands[0], [k, i] = c.id.split('#'), vals = {};
    GEAR_STEPS.forEach((g, j) => { if (vals[c.v[j]] == null) vals[c.v[j]] = g; });
    S.canMap.gear = { k, i: +i, n: 1, le: false, scale: 1, vals, learned: true };
    save(); gearShown = null;
    $('gearLearnTxt').textContent = '';
    $('gearLearnRes').textContent = `✓ تم تعلّم الجير (${k} بايت ${i}: ${GEAR_STEPS.map((g, j) => g + '=' + c.v[j]).join(' ')})` + (cands.length > 1 ? ` — ${cands.length} احتمالات` : '');
    if (S.voice) say('تم تعلم ناقل الحركة');
    gearLearn = null;
  }
  {
    const gb = $('gearBox'); let t = 0;
    const down = () => { clearTimeout(t); t = setTimeout(startGearLearn, 700); }, up = () => clearTimeout(t);
    // صندوق Raise في الكامري لا يرسل وضع الجير (R فقط)، لذلك أُلغي التعلّم بالضغط المطوّل
    void down; void up;
    $('gearLearnOk').onclick = () => { if (gearLearn) gearLearnStep(); else $('gearDlg').close(); };
    $('gearLearnReset').onclick = () => { S.canMap.gear = { ...(CARS[S.car].canMap.gear || {}) }; if (!S.canMap.gear.k) delete S.canMap.gear; save(); gearShown = null; gearLearn = null; $('gearDlg').close(); };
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
    // لا توجد قراءة لمستوى الخزان في CAN: المستوى يتناسب مع المسافة المتبقية التي يحسبها كمبيوتر السيارة
    if (live.canRange != null) {
      if (live.canRange > S.rangeFull) { S.rangeFull = Math.round(live.canRange); save(); }
      T.fuelL = Math.min(S.tank, live.canRange / S.rangeFull * S.tank);
    }
    const rpm = canRead('rpm');
    if (rpm != null && rpm >= 0 && rpm < 9000 && live.obdFuel == null && !live.obdOn) live.rpm = rpm;
    live.odo = canRead('odo');
    // ناقل الحركة: من CAN بعد الربط، وإلا تقدير مؤقت من الحركة
    const gm = S.canMap.gear; let g = null;
    if (gm) {
      const raw = canRead('gear');
      if (raw != null) {
        g = (gm.vals || {})[String(Math.round(raw))] || null;
        // قيمة غير معروفة في الجير المتعلَّم = غالباً وضع سبورت مع رقم الغيار
      }
    }
    if (live.obdGear) g = live.obdGear;   // من قطعة OBD (أدق: P R N D S1..S6)
    live.gearReal = !!g;
    // بلا قراءة حقيقية: لا نُبقي R بعد انتهاء إشارة الرجوع، والوقوف = P
    live.gear = g || (live.speed > 3 ? 'D' : (live.gear === 'R' ? 'P' : live.gear || 'P'));
    drawGear();
    // الاستهلاك المحسوب في الخلفية أثناء السير فقط (من خدمة أندرويد)
    if (Android.econ) try {
      const e = JSON.parse(Android.econ()); live.econ = e;
      if (S.learn && e.l100 > 3 && e.l100 < 30) {
        const c = +e.l100.toFixed(1);
        if (c !== +S.cons) { S.cons = c; if (Date.now() - (live.econSaved || 0) > 60000) { save(); live.econSaved = Date.now(); } }
      }
    } catch (_) {}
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
