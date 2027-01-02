/* لانشر السيارة — المنطق الرئيسي */
(() => {
  const $ = id => document.getElementById(id);
  /* ---------- حفظ دائم ----------
     تخزين المتصفح (localStorage) قد يرجع لقيمة قديمة إذا انقطعت كهرباء الشاشة مع إطفاء السيارة قبل أن يُكتب على القرص.
     لذلك تُنسخ المفاتيح المهمة في تخزين أندرويد (يُكتب فوراً)، وعند التشغيل تُسترجع منه. */
  const KEEP = new Set(['settings', 'trip', 'presses', 'trips', 'curTrip', 'park', 'praySaid', 'aliveAt', 'lastPos', 'dtcLast', 'dtcSaid']);
  if (window.Android && Android.kvSet) {
    try {
      const all = JSON.parse(Android.kvAll());
      for (const k in all) if (KEEP.has(k)) localStorage.setItem(k, all[k]);
      for (const k of KEEP) { const v = localStorage.getItem(k); if (v != null && !(k in all)) Android.kvSet(k, v); }  // أول تشغيل بعد التحديث
    } catch (e) {}
    const _set = Storage.prototype.setItem, _rm = Storage.prototype.removeItem;
    localStorage.setItem = function (k, v) { _set.call(this, k, v); if (KEEP.has(k)) try { Android.kvSet(k, String(v)); } catch (e) {} };
    localStorage.removeItem = function (k) { _rm.call(this, k); if (KEEP.has(k)) try { Android.kvRemove(k); } catch (e) {} };
  }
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
    theme: 'auto', accent: 'teal', gaugeMax: 220, wake: true, demo: false, digits: 'arab', hijri: true, carColor: '#eef0ee', style: 'classic', voice: true, vaMode: 'google', twinColor: 'orange', twinLeft: 'clock', twinViz: true, musicApp: '', musicAppName: '', zikr: true, zikrIdle: 'sys', zikrSound: true, zikrStop: false, alertsOff: {}, apps: DEFAULT_APPS,
  };
  const load = (k, d) => { try { return { ...d, ...JSON.parse(localStorage.getItem(k) || '{}') }; } catch { return { ...d }; } };
  let S = load('settings', DEF);
  if (S.zikrIdle === 2) S.zikrIdle = 'sys';   // الافتراضي القديم (1.0.59) ← حسب سكون الجهاز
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
  const live = { speed: 0, src: 'GPS', obdSpeed: null, obdFuel: null, fuelUnsupported: false, coolant: null, batt: null, rpm: null, heading: null, alt: null, gpsOk: false, lastFix: null, obdOn: false };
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
    buildRose(); buildSuper(); buildRpmBar();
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
  // شريط دوران المحرك العمودي (كل الأنماط)
  const RB_N = 28; let rbSegs = [], rbLit = -1;
  function buildRpmBar() {
    const g = $('rbSegs'); g.innerHTML = '';
    for (let i = RB_N - 1; i >= 0; i--) g.insertAdjacentHTML('beforeend', `<i class="${(i + 1) / RB_N * SMAX > SRED ? 'red' : ''}" data-i="${i}"></i>`);
    rbSegs = [...g.children].reverse(); rbLit = -1;
    $('rbNums').innerHTML = [7, 6, 5, 4, 3, 2, 1, 0].map(k => `<span class="${k * 1000 >= SRED ? 'red' : ''}">${k}</span>`).join('');
  }
  function drawRpmBar() {
    if (live.rpm == null) return;
    $('rpmBar').hidden = false;
    $('rbVal').textContent = Math.round(live.rpm);
    const n = Math.round(Math.max(0, Math.min(1, live.rpm / SMAX)) * RB_N);
    if (n === rbLit) return; rbLit = n;
    rbSegs.forEach((el, i) => el.classList.toggle('on', i < n));
  }
  function drawSuper(v) {
    drawRpmBar();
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
    document.body.className = document.body.className.replace(/twc-\w+/g, '').trim(); if (S.twinColor && S.twinColor !== 'orange') document.body.classList.add('twc-' + S.twinColor);
    const tw = S.style === 'twin' || S.style === 'wings';
    document.body.classList.toggle('twin', tw); document.body.classList.toggle('wings', S.style === 'wings'); $('twinView').hidden = !tw;
    if (S.style === 'wings' && (S.twinColor || 'orange') === 'orange') document.body.classList.add('twc-amber');   // الأجنحة ذهبية افتراضياً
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
    // البطارية بجانب الحرارة (كلاهما من قطعة OBD)
    const bt = live.batt != null ? `🔋 ${live.batt.toFixed(1)} فولت` : '';
    $('coolantNote').textContent = live.coolant != null ? '°م' + (bt ? ' • ' + bt : '') : bt || (live.obdOn ? '°م' : 'يحتاج قطعة OBD');
    $('coolantNote').classList.toggle('warn', live.batt != null && live.batt < 11.8);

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
  let beepN = 0, lastBeep = 0;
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
    if (speedKmh <= S.limit - 3) beepN = 0;   // انتهى التجاوز
    if (S.beep && !S.voice && speedKmh > S.limit && beepN < 2 && Date.now() - lastBeep > 5000) { beep(); lastBeep = Date.now(); beepN++; }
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
  S.swc = S.swc || { count: [], reset: [] }; S.swc.voice = S.swc.voice || [];
  S.swcNames = S.swcNames || {};
  let swcWait = null, swcSeq = 0;   // swcWait: 'count' | 'reset' أثناء انتظار ضغطة زر
  function addPressBox() {
    if ($('pressBox')) $('pressBox').remove();
    const b = document.createElement('button');
    b.id = 'pressBox'; b.className = 'press-box';
    b.innerHTML = '<span class="pb-lbl">الاستغفار</span><b id="pbNum">0</b><small id="pbSub"></small>';
    let t = null;
    b.addEventListener('pointerdown', () => { t = setTimeout(() => { t = null; startSwcLearn(); }, 700); });
    b.addEventListener('pointerup', () => { if (t) { clearTimeout(t); t = null; if (S.pbTap) countUp('tap'); } });
    b.addEventListener('pointerleave', () => { if (t) { clearTimeout(t); t = null; } });
    b.addEventListener('contextmenu', e => e.preventDefault());
    $('appsBottom').appendChild(b);
    renderPresses();
  }
  function renderPresses() {
    if (!$('pbNum')) return;
    $('pbNum').textContent = P.n;
    $('pbSub').textContent = swcWait ? 'اضغط الزر في المقود…'
      : !S.swc.count.length && !S.pbTap ? 'اضغط مطولاً لتعيين الأزرار' : '';
    $('pressBox').classList.toggle('learn', !!swcWait);
  }
  function countUp(id) {
    P.n++; P.by[id] = (P.by[id] || 0) + 1; savePresses(); renderPresses();
    const el = $('pbNum'); if (el) { el.classList.remove('pop'); void el.offsetWidth; el.classList.add('pop'); }
  }
  const swcLabel = id => S.swcNames[id] || ('زر ' + (id.startsWith('can:') ? 'المقود ' : '') + id.split(':')[1]);
  function renderSwcDlg() {
    const rows = [...S.swc.count.map(id => [id, 'count']), ...S.swc.reset.map(id => [id, 'reset']), ...S.swc.voice.map(id => [id, 'voice'])];
    $('swcList').innerHTML = rows.length ? '' : '<p class="hint">لا توجد أزرار معيّنة.</p>';
    rows.forEach(([id, k]) => {
      const r = document.createElement('div'); r.className = 'swc-row';
      r.innerHTML = `<input type="text" maxlength="20"><select><option value="count">يزيد العدّاد</option><option value="reset">يصفّر العدّاد</option><option value="voice">المساعد الصوتي 🎤</option></select><span class="swc-n"></span><button type="button" class="btn ghost" title="حذف">✕</button>`;
      const [inp, sel, n, del] = r.children;
      inp.value = swcLabel(id); inp.onchange = () => { S.swcNames[id] = inp.value.trim(); save(); };
      sel.value = k; sel.onchange = () => { S.swc[k] = S.swc[k].filter(x => x !== id); S.swc[sel.value].push(id); save(); renderSwcDlg(); };
      n.textContent = k === 'count' ? (P.by[id] || 0) + ' ضغطة' : '';
      del.onclick = () => { S.swc[k] = S.swc[k].filter(x => x !== id); delete S.swcNames[id]; save(); renderSwcDlg(); renderPresses(); };
      $('swcList').appendChild(r);
    });
    $('swcWait').hidden = !swcWait;
    $('swcWait').textContent = swcWait === 'voice' ? '⏳ اضغط الآن الزر اللي تبغاه للمساعد الصوتي في المقود…' : swcWait === 'reset' ? '⏳ اضغط الآن الزر اللي تبغاه للتصفير في المقود…' : '⏳ اضغط الآن الزر اللي تبغاه يزيد العدّاد في المقود…';
    $('swcTap').checked = !!S.pbTap;
  }
  function startSwcLearn() { swcWait = null; renderSwcDlg(); $('swcDlg').showModal(); }
  function swcAdd(k) {
    if (!NATIVE || !Android.keyEvents) { toast('متاح على شاشة السيارة فقط'); return; }
    swcWait = swcWait === k ? null : k; renderSwcDlg(); renderPresses();
  }
  $('swcAddCount').onclick = () => swcAdd('count');
  $('swcAddReset').onclick = () => swcAdd('reset');
  $('swcAddVoice').onclick = () => swcAdd('voice');
  $('swcTap').onchange = () => { S.pbTap = $('swcTap').checked; save(); renderPresses(); };
  $('swcZero').onclick = () => { P = { n: 0, by: {} }; savePresses(); renderPresses(); renderSwcDlg(); };
  $('swcClear').onclick = () => { if (!confirm('مسح كل الأزرار المعيّنة؟')) return; S.swc = { count: [], reset: [], voice: [] }; S.swcNames = {}; save(); renderSwcDlg(); renderPresses(); };
  $('swcDlg').addEventListener('close', () => { swcWait = null; renderPresses(); });
  function onSwc(id) {
    if (swcWait) {
      if (S.swc.count.includes(id) || S.swc.reset.includes(id) || S.swc.voice.includes(id)) { toast('هذا الزر معيّن من قبل: ' + swcLabel(id)); return; }
      S.swc[swcWait].push(id); swcWait = null; save();
      if (S.voice) say('تم تعيين الزر');
      renderSwcDlg(); renderPresses(); return;
    }
    if ($('swcDlg').open) return;
    if (S.swc.reset.includes(id)) { P = { n: 0, by: {} }; savePresses(); renderPresses(); return; }
    if (S.swc.count.includes(id)) countUp(id);
    if (S.swc.voice.includes(id)) vaToggle();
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
  /* ---------- واجهة «دائرتين» ---------- */
  (function twin() {
    const NS = 'http://www.w3.org/2000/svg';
    let tk = '';
    for (let i = 0; i < 60; i++) { const a = i * 6 * Math.PI / 180, big = i % 5 === 0, r1 = big ? 112 : 120, r2 = 128;
      tk += `<line x1="${150 + r1 * Math.sin(a)}" y1="${150 - r1 * Math.cos(a)}" x2="${150 + r2 * Math.sin(a)}" y2="${150 - r2 * Math.cos(a)}" class="${big ? 'b' : ''}"/>`; }
    $('twTicks').innerHTML = tk;
    $('twEq').innerHTML = '<i></i>'.repeat(44);
    const isTw = () => S.style === 'twin' || S.style === 'wings', isW = () => S.style === 'wings';
    const eq = [...$('twEq').children];
    document.querySelectorAll('.tw-media button').forEach(b => b.onclick = () => !NATIVE ? toast(b.getAttribute('aria-label')) : (b.closest('.tw-pmedia') && !S.musicApp || S.musicApp === 'internal') && srcBt && Android.mediaCmdFor ? btCmd(b.dataset.k) : (b.closest('.tw-pmedia') && !S.musicApp || S.musicApp === 'internal') && Android.lpCmd ? Android.lpCmd(b.dataset.k) : Android.mediaCmdFor ? Android.mediaCmdFor(b.dataset.k, S.musicApp || '') : Android.mediaCmd ? Android.mediaCmd(b.dataset.k) : Android.mediaKey(b.dataset.k));
    // مشغل الأغاني في الدائرة اليسار: العنوان وصورة الألبوم من أي مشغل (مشغل الأضواء أولاً)
    const ADWA = 'com.adwakamma.player';
    const internal = () => !S.musicApp || S.musicApp === 'internal';   // مشغل اللانشر المدمج (الافتراضي)
    // المصدر: مشغل اللانشر إن كان يشغّل، وإلا أغنية الهاتف عبر البلوتوث إن كانت حديثة
    let srcBt = false, btLast = '', btSrcAt = 0;
    // صوت البلوتوث يخرج فقط والبلوتوث هو «المصدر» في الشاشة: نفتح تطبيقه لحظة ثم نرجع
    function btCmd(k) {
      try { Android.lpCmd && Android.lpCmd('yield'); } catch (e) {}
      if (Date.now() - btSrcAt > 60000 && Android.btToFront) { btSrcAt = Date.now(); Android.btToFront(); setTimeout(() => { try { Android.mediaCmdFor(k, 'com.syu.bt'); } catch (e) {} }, 1500); }
      else try { Android.mediaCmdFor(k, 'com.syu.bt'); } catch (e) {}
    }
    const NPs = w => {
      if (!(internal() && Android.lpStatus)) { srcBt = false; return Android.nowPlaying(w); }
      const lp = Android.lpStatus(w); let o = {}; try { o = JSON.parse(lp); } catch (e) {}
      if (o.state === 'play' || o.state === 'loading' || !Android.btMusic) { srcBt = false; return lp; }
      let b = {}; try { b = JSON.parse(Android.btMusic()); } catch (e) {}
      if (b.title && b.age < Math.max((b.dur || 0) + 120000, 900000)) { if (!srcBt || b.title !== btLast) { btLast = b.title; try { Android.lpCmd('yield'); } catch (e) {} } srcBt = true; return JSON.stringify(b); }
      srcBt = false; return lp;
    };
    let np = {}, artKey = null;
    $('twAllow').onclick = () => NATIVE && Android.openMediaAccess();
    $('twArt').onclick = () => {
      if (!NATIVE) return;
      if (srcBt) return Android.launch('com.syu.bt');
      if (internal()) return $('twSongsBtn').click();
      const pkg = S.musicApp || np.pkg || ADWA;
      if (!Android.launch(pkg) && pkg !== ADWA) Android.launch(ADWA);
    };
    let twPrayAt = 0;
    function player() {
      const w = isW(), on = w || S.twinLeft === 'player';
      const host = document.querySelector(w ? '.tw-right' : '.tw-left');   // الأجنحة: الساعة يساراً والمشغل يميناً
      if ($('twPlayer').parentNode !== host) host.appendChild($('twPlayer'));
      $('twPlayer').hidden = !on;
      document.querySelector('.tw-left').classList.toggle('as-player', on && !w);
      document.querySelector('.tw-right').classList.toggle('as-player', on && w);
      if (!on || !NATIVE || !Android.nowPlaying) return;
      try { np = JSON.parse(NPs(false)) || {}; } catch (e) { np = {}; }
      $('twAllow').hidden = np.perm !== false;
      $('twPlayer').classList.toggle('bt', !!srcBt);
      $('twTitle').textContent = (srcBt && np.title ? 'ᛒ ' : '') + np.title || (np.ok === false ? 'مشغل الأغاني' : 'لا يوجد تشغيل');
      $('twArtist').textContent = np.artist || (np.title ? '' : internal() ? 'اضغط «الأغاني» واختر' : 'اضغط الصورة لفتح المشغل');
      $('twPlayBtn').textContent = np.playing ? '⏸' : '▶';
      $('twProg').setAttribute('stroke-dasharray', `${np.dur > 0 ? Math.min(100, np.pos / np.dur * 100) : 0} 100`);
      const mmss = ms => { const t = Math.max(0, Math.round(ms / 1000)); return Math.floor(t / 60) + ':' + String(t % 60).padStart(2, '0'); };
      $('twTime').textContent = np.dur > 0 ? mmss(np.pos) + ' / ' + mmss(np.dur) : '';
      if ((np.artKey || '') !== artKey) {
        artKey = np.artKey || '';
        let art = '';
        if (artKey) try { art = JSON.parse(NPs(true)).art || ''; } catch (e) {}
        $('twArtImg').hidden = !art; $('twArtPh').hidden = !!art;
        if (art) $('twArtImg').src = art;
      }
    }
    function dock() {
      const box = $('twDock'); box.innerHTML = '';
      const list = S.apps.slice(0, 6).map((a, i) => ({ a, i }));
      const n = list.length + (NATIVE ? 1 : 0);
      list.forEach(({ a, i }, k) => box.appendChild(item(k, n, a, () => launch(a.target), () => pickApp(i))));
      if (NATIVE) box.appendChild(item(n - 1, n, { name: 'التطبيقات', icon: '▦', color: '#1e88e5' }, () => $('btnDrawer').click()));
    }
    function item(k, n, a, fn, longFn) {
      const b = document.createElement('button'); b.className = 'tw-app';
      const t = n > 1 ? k / (n - 1) : .5, x = 14 + t * 72, y = isW() ? 8 : 10 + Math.pow((t - .5) * 2, 2) * 46;  // قوس يرتفع عند الطرفين
      b.style.left = x + '%'; b.style.bottom = y + 'px';
      const real = NATIVE && a.target && !/^(https?:|geo:|intent:)/.test(a.target) ? Android.appIcon(a.target) : '';
      b.innerHTML = real ? '<img class="ic real" alt="">' : `<span class="ic" style="background:${a.color || '#37474f'}">${a.icon || '◻'}</span>`;
      b.insertAdjacentHTML('beforeend', '<span></span>');
      if (real) b.firstChild.src = real;
      b.lastChild.textContent = a.name;
      let tm = null, ld = false;
      if (longFn) { b.addEventListener('pointerdown', () => { ld = false; tm = setTimeout(() => { ld = true; longFn(); }, 650); });
        ['pointerup', 'pointerleave', 'pointercancel'].forEach(ev => b.addEventListener(ev, () => clearTimeout(tm))); }
      b.oncontextmenu = e => e.preventDefault();
      b.onclick = () => { if (!ld) fn(); };
      return b;
    }
    let lanePh = 0, lastT = performance.now(), dockKey = '';
    function lanes(dt) {   // خطوط الطريق تتحرك حسب السرعة
      lanePh = (lanePh + dt * (0.15 + live.speed / 60)) % 1;
      let h = '';
      for (let i = 0; i < 7; i++) { const f = ((i + lanePh) / 7), p = f * f, y = 150 + p * 320, w = 2 + p * 9, hh = 4 + p * 26;
        h += `<rect x="${512 - w / 2}" y="${y}" width="${w}" height="${hh}" rx="${w / 2}"/>`; }
      $('twLanes').innerHTML = h;
    }
    // اهتزاز مع الموسيقى: طيف الصوت الحقيقي من الشاشة إن توفر
    let vizOn = false, vizTry = 0, vizAt = 0, vizLv = null, vizPermAsked = false;
    function vizTick(t) {
      const want = NATIVE && Android.vizStart && isTw() && S.twinViz !== false && !document.hidden;
      if (!want) { if (vizOn) { Android.vizStop(); vizOn = false; } vizLv = null; return; }
      if (!vizOn && t - vizTry > 10000) { vizTry = t;
        const r = Android.vizStart(44);
        if (r === 'on') vizOn = true; else if (r === 'perm') { if (vizPermAsked) vizTry = t + 1e9; vizPermAsked = true; } }
      if (vizOn && t - vizAt > 45) { vizAt = t; const l = Android.vizLevels(); vizLv = l ? l.split(',').map(Number) : null; }
    }
    function loop(t) {
      vizTick(t);
      if (isTw() && !document.hidden && vizLv) {
        const nb = isW() ? 44 : 15;
        eq.forEach((e, i) => { if (i >= nb) return;
          const j = isW() ? i : (i < 8 ? 7 - i : i - 7) * 2;   // دائرتين: الجهير بالوسط
          const v = (vizLv[Math.min(vizLv.length - 1, j)] || 0) / 99;
          e.style.height = (4 + v * (isW() ? 66 : 56)) + 'px'; });
        const bass = ((vizLv[0] || 0) + (vizLv[1] || 0) + (vizLv[2] || 0)) / 297;
        $('twArt').style.transform = `scale(${1 + bass * 0.09})`;
        document.querySelector('.tw-car').style.filter = `drop-shadow(0 10px ${14 + bass * 30}px rgba(var(--twrgb),${0.45 + bass * 0.5}))`;
        lanes(Math.min(.1, (t - lastT) / 1000)); lastT = t; requestAnimationFrame(loop); return;
      }
      if (isTw() && !document.hidden) {
        const dt = Math.min(.1, (t - lastT) / 1000);
        lanes(dt);
        const lvl = live.rpm ? Math.min(1, live.rpm / 6000) : Math.min(1, live.speed / 140);
        const nb = isW() ? 44 : 15, mid = (nb - 1) / 2;
        eq.forEach((e, i) => { if (i >= nb) return; const c = isW() ? 0.35 + 0.65 * (0.5 + 0.5 * Math.sin(i * 2.3) * Math.cos(i * 0.7)) : 1 - Math.abs(i - mid) / (mid + 1); e.style.height = (6 + c * (10 + lvl * 44) * (0.55 + 0.45 * Math.sin(t / 160 + i * 1.7) ** 2)) + 'px'; });
      }
      lastT = t; requestAnimationFrame(loop);
    }
    requestAnimationFrame(loop);
    // لوحة منبثقة: تنقل بطاقة الخريطة أو الوقود الأصلية (بكل أزرارها) ثم تعيدها مكانها
    let moved = null;
    function panelClose() {
      if (moved) { moved.home.insertBefore(moved.el, moved.next); if (moved.el.id === 'twSongs' || moved.el.id === 'twLive') moved.el.hidden = true; moved = null; }
      $('twPanel').hidden = true;
      try { map && setTimeout(() => map.invalidateSize(), 50); } catch (e) {}
    }
    function panelOpen(el) {
      const same = moved && moved.el === el; panelClose(); if (same) return;
      moved = { el, home: el.parentNode, next: el.nextSibling };
      $('twSlot').appendChild(el); $('twPanel').hidden = false;
      try { map && setTimeout(() => map.invalidateSize(), 80); } catch (e) {}
    }
    window.__twPanelClose = panelClose;
    $('twX').onclick = panelClose;
    $('twMapBtn').onclick = () => panelOpen($('navCard'));
    $('twFuelBtn').onclick = () => panelOpen(document.querySelector('.fuel-card'));
    // قائمة الأغاني: اختر واشغّل في مشغل الأضواء دون فتحه
    let songs = null, sView = 'songs', sAlbum = null;
    const artCache = {};
    const mmS = ms => { const t = Math.round(ms / 1000); return Math.floor(t / 60) + ':' + String(t % 60).padStart(2, '0'); };
    function songRow(x, box) {
      const b = document.createElement('button'); b.type = 'button'; b.className = 'tw-srow';
      b.innerHTML = '<span class="tw-sn"></span><span class="tw-sa"></span><i></i>';
      b.children[0].textContent = (x.v ? '🎬 ' : '') + x.t; b.children[1].textContent = [x.a, sView === 'songs' ? x.al : ''].filter(Boolean).join(' · '); b.children[2].textContent = x.d > 0 ? mmS(x.d) : '';
      b.onclick = () => { if (internal() && Android.lpPlay && !x.v) { const q = (box.__q || [x]).filter(y => !y.v); Android.lpPlay(JSON.stringify(q), Math.max(0, q.indexOf(x))); toast('▶ ' + x.t, 2000); panelClose(); setTimeout(player, 400); return; }
        if (internal() && x.v) { try { Android.playSongIn(String(x.id), x.p || '', '-'); } catch (e) {} panelClose(); return; }
        try { Android.playSongIn ? Android.playSongIn(String(x.id), x.p || '', S.musicApp || '') : Android.playSong(String(x.id), x.p || ''); } catch (e) {} toast('▶ ' + x.t, 2000); panelClose(); };
      box.appendChild(b);
    }
    function lazyArt(img, al) {
      if (artCache[al.ai] !== undefined) { if (artCache[al.ai]) img.src = artCache[al.ai]; return; }
      const io = new IntersectionObserver(es => { if (!es[0].isIntersecting) return; io.disconnect();
        setTimeout(() => { let d = ''; try { d = (Android.mediaArt ? Android.mediaArt(String(al.ai || 0), String(al.first), al.firstPath || '') : Android.albumArt(String(al.ai), String(al.first))) || ''; } catch (e) {} artCache[al.ai] = d; if (d) img.src = d; }, 0); });
      io.observe(img.parentNode);   // الصورة مخفية قبل التحميل فلا تُرصد هي نفسها
    }
    function albums() {
      const m = new Map();
      for (const x of songs || []) { const k = x.ai || x.al; let a = m.get(k); if (!a) m.set(k, a = { ai: x.ai, name: x.al || 'بدون ألبوم', artist: x.a, first: x.id, firstPath: x.p, list: [] }); a.list.push(x); if (a.artist !== x.a) a.artist = a.artist && x.a ? 'فنانون متعددون' : (a.artist || x.a); }
      return [...m.values()].sort((a, b) => a.name.localeCompare(b.name, 'ar'));
    }
    function songsRender() {
      const q = $('twSongQ').value.trim().toLowerCase(), box = $('twSList');
      const has = x => !q || (x.t + ' ' + x.a + ' ' + (x.al || '')).toLowerCase().includes(q);
      document.querySelectorAll('.tw-stabs [data-v]').forEach(b => { b.classList.toggle('on', b.dataset.v === sView); b.hidden = !!sAlbum; });
      $('twSBack').hidden = !sAlbum;
      box.innerHTML = ''; box.classList.toggle('grid', sView === 'albums' && !sAlbum);
      if (!songs) { box.innerHTML = '<p class="tw-sempty">جاري التحميل…</p>'; return; }
      // بطاقة البلوتوث: تظهر فقط والهاتف يرسل أغنية (تختفي إذا انقطع)
      if (!sAlbum && NATIVE && Android.btMusic) { let bt = {}; try { bt = JSON.parse(Android.btMusic()); } catch (e) {}
        if (bt.title && bt.age < Math.max((bt.dur || 0) + 120000, 900000)) {
          const c = document.createElement('div'); c.className = 'tw-btcard';
          c.innerHTML = '<div class="tw-btic">📱</div><div class="tw-bttx"><small>من الهاتف (بلوتوث)</small><b></b><span></span></div><div class="tw-btk"><button type="button" data-k="prev">⏮</button><button type="button" data-k="play">⏯</button><button type="button" data-k="next">⏭</button></div>';
          c.querySelector('b').textContent = bt.title; c.querySelector('span').textContent = bt.artist || '';
          c.querySelectorAll('button').forEach(b => b.onclick = e => { e.stopPropagation(); btCmd(b.dataset.k); });
          c.onclick = () => { try { Android.lpCmd && Android.lpCmd('pause'); } catch (x) {} Android.launch('com.syu.bt'); };
          box.appendChild(c);
        } }
      if (sAlbum) {
        const hd = document.createElement('div'); hd.className = 'tw-ahead'; hd.innerHTML = '<img alt=""><div><b></b><span></span></div>';
        hd.querySelector('b').textContent = sAlbum.name; hd.querySelector('span').textContent = (sAlbum.artist || '') + ' · ' + sAlbum.list.length + ' أغنية';
        lazyArt(hd.querySelector('img'), sAlbum); box.appendChild(hd);
        box.__q = sAlbum.list.filter(has); box.__q.forEach(x => songRow(x, box)); return;
      }
      if (sView === 'albums') {
        const l = albums().filter(a => !q || (a.name + ' ' + a.artist).toLowerCase().includes(q) || a.list.some(has));
        if (!l.length) { box.innerHTML = '<p class="tw-sempty">لا توجد ألبومات</p>'; return; }
        for (const a of l.slice(0, 400)) {
          const b = document.createElement('button'); b.type = 'button'; b.className = 'tw-alb';
          b.innerHTML = '<div class="tw-acov"><img alt=""><span>💿</span></div><b></b><small></small>';
          b.querySelector('b').textContent = a.name; b.querySelector('small').textContent = a.list.length + ' أغنية' + (a.artist ? ' · ' + a.artist : '');
          const img = b.querySelector('img'); img.onload = () => b.classList.add('art'); lazyArt(img, a);
          b.onclick = () => { sAlbum = a; $('twSongQ').value = ''; songsRender(); box.scrollTop = 0; };
          box.appendChild(b);
        }
        return;
      }
      const l = songs.filter(has).slice(0, 300);
      if (!l.length) { box.innerHTML = '<p class="tw-sempty">لا توجد أغانٍ</p>'; return; }
      box.__q = songs.filter(has); l.forEach(x => songRow(x, box));
    }
    document.querySelectorAll('.tw-stabs [data-v]').forEach(b => b.onclick = () => { sView = b.dataset.v; sAlbum = null; songsRender(); $('twSList').scrollTop = 0; });
    $('twSBack').onclick = () => { sAlbum = null; songsRender(); };
    $('twSongQ').oninput = songsRender;
    $('twSongsBtn').onclick = () => {
      if (!NATIVE || !Android.songList) return toast('القائمة تعمل على الشاشة فقط', 2500);
      let r = {}; try { r = JSON.parse(Android.songList() || '{}'); } catch (e) {}
      if (r.perm === false) { try { Android.openMediaAccess(); } catch (e) {} return toast('وافق على إذن ملفات الصوت ثم اضغط «الأغاني» مرة ثانية', 4000); }
      songs = (r.list || []).sort((a, b) => a.t.localeCompare(b.t, 'ar')); sAlbum = null; $('twSongQ').value = ''; $('twSongs').hidden = false; panelOpen($('twSongs')); songsRender();
    };
    // البث المباشر: إذاعات (دليل radio-browser) وقنوات تلفزيون مجانية (قوائم iptv-org)
    const LV_C = [['OM', 'عُمان'], ['SA', 'السعودية'], ['AE', 'الإمارات'], ['KW', 'الكويت'], ['QA', 'قطر'], ['BH', 'البحرين'], ['EG', 'مصر'], ['JO', 'الأردن'], ['QURAN', 'القرآن الكريم']];
    const RB = ['de1', 'de2', 'fi1', 'at1'].map(x => `https://${x}.api.radio-browser.info/json/stations/`);
    let lvView = 'radio', lvData = {}, lvBusy = false;
    const lvFav = () => { try { return JSON.parse(localStorage.getItem('lvFav') || '[]'); } catch (e) { return []; } };
    const lvSetFav = a => localStorage.setItem('lvFav', JSON.stringify(a));
    $('lvCountry').innerHTML = LV_C.map(([k, n]) => `<option value="${k}">${n}</option>`).join('');
    $('lvCountry').value = localStorage.getItem('lvC') || 'OM';
    async function lvGet(url, timeout) { const c = new AbortController(); const t = setTimeout(() => c.abort(), timeout || 9000); try { const r = await fetch(url, { signal: c.signal }); if (!r.ok) throw new Error(r.status); return r; } finally { clearTimeout(t); } }
    async function lvRadio(cc) {
      const q = cc === 'QURAN' ? 'search?tag=quran&hidebroken=true&order=clickcount&reverse=true&limit=150' : `search?countrycode=${cc}&hidebroken=true&order=clickcount&reverse=true&limit=200`;
      for (const b of RB) try { const a = await (await lvGet(b + q)).json(); const seen = new Set();
        return a.filter(x => x.url_resolved && !seen.has(x.name.trim()) && seen.add(x.name.trim())).map(x => ({ k: 'r', n: x.name.trim(), u: x.url_resolved, i: x.favicon || '', c: cc })); } catch (e) {}
      throw new Error('radio');
    }
    async function lvTv(cc) {
      if (cc === 'QURAN') { const all = []; for (const c of ['sa', 'eg', 'ae', 'kw']) try { all.push(...await lvTv(c.toUpperCase())); } catch (e) {} return all.filter(x => /quran|قرآن|sunnah|makkah|madinah|مكة/i.test(x.n)); }
      const t = await (await lvGet(`https://raw.githubusercontent.com/iptv-org/iptv/master/streams/${cc.toLowerCase()}.m3u`)).text();
      const out = [], seen = new Set(); let name = '';
      for (const l of t.split('\n')) { const s = l.trim();
        if (s.startsWith('#EXTINF')) name = s.slice(s.lastIndexOf(',') + 1).replace(/\s*\[.*?\]\s*/g, '').trim();
        else if (s && !s.startsWith('#') && name) { const key = name.replace(/\s*\(\d+p\)/, ''); if (!seen.has(key)) { seen.add(key); out.push({ k: 't', n: name.replace(/\s*\(\d+p\)/, ''), u: s, c: cc }); } name = ''; } }
      return out;
    }
    async function lvLoad() {
      const cc = $('lvCountry').value, key = lvView + ':' + cc;
      if (lvView === 'fav') return lvRender(lvFav());
      const cached = (() => { try { const o = JSON.parse(localStorage.getItem('lv:' + key) || 'null'); return o && Date.now() - o.at < 86400000 ? o.list : null; } catch (e) { return null; } })();
      if (cached) { lvData[key] = cached; return lvRender(cached); }
      if (lvBusy) return; lvBusy = true; $('lvList').innerHTML = '<div class="tw-sempty">جاري التحميل…</div>';
      try { const list = lvView === 'radio' ? await lvRadio(cc) : await lvTv(cc); lvData[key] = list; try { localStorage.setItem('lv:' + key, JSON.stringify({ at: Date.now(), list })); } catch (e) {} lvRender(list); }
      catch (e) { $('lvList').innerHTML = '<div class="tw-sempty">تعذّر التحميل — تأكد من الإنترنت</div>'; }
      finally { lvBusy = false; }
    }
    function lvPlay(list, x) {
      if (!NATIVE) return toast('▶ ' + x.n, 2000);
      const same = list.filter(y => y.k === x.k);
      if (x.k === 't' && Android.tvPlay) {
        if (Android.speedNow && Android.speedNow() > 8) toast('🚗 أثناء القيادة: الصوت فقط — للركاب اضغط «الركاب يشاهدون»', 4000);
        Android.tvPlay(JSON.stringify(same.map(y => ({ n: y.n, u: y.u }))), Math.max(0, same.indexOf(x)));
      } else if (Android.lpPlay) {
        Android.lpPlay(JSON.stringify(same.map(y => ({ id: 'live', p: y.u, t: y.n, a: '📻 بث مباشر' }))), Math.max(0, same.indexOf(x)));
        toast('📻 ' + x.n, 2500); setTimeout(player, 600);
      }
      panelClose();
    }
    function lvRender(list) {
      const q = $('lvQ').value.trim().toLowerCase(), box = $('lvList'); box.innerHTML = '';
      $('lvCountry').hidden = lvView === 'fav';
      const favs = lvFav(), isFav = x => favs.some(f => f.u === x.u);
      const rows = list.filter(x => !q || x.n.toLowerCase().includes(q));
      if (!rows.length) { box.innerHTML = `<div class="tw-sempty">${lvView === 'fav' ? 'اضغط ☆ بجانب أي قناة أو إذاعة لإضافتها هنا' : 'لا توجد نتائج'}</div>`; return; }
      for (const x of rows.slice(0, 300)) {
        const b = document.createElement('div'); b.className = 'tw-srow lv-row-item';
        b.innerHTML = '<span class="tw-sn"></span><span class="tw-sa"></span><i class="lv-star"></i>';
        b.children[0].textContent = (x.k === 't' ? '📺 ' : '📻 ') + x.n;
        b.children[1].textContent = (LV_C.find(c => c[0] === x.c) || [, ''])[1];
        b.children[2].textContent = isFav(x) ? '★' : '☆';
        b.onclick = () => lvPlay(rows, x);
        b.children[2].onclick = e => { e.stopPropagation(); let f = lvFav(); f = isFav(x) ? f.filter(y => y.u !== x.u) : [...f, x]; lvSetFav(f); favs.length = 0; favs.push(...f); lvView === 'fav' ? lvRender(f) : (b.children[2].textContent = isFav(x) ? '★' : '☆'); };
        box.appendChild(b);
      }
    }
    document.querySelectorAll('#twLive [data-lv]').forEach(b => b.onclick = () => { lvView = b.dataset.lv; document.querySelectorAll('#twLive [data-lv]').forEach(y => y.classList.toggle('on', y === b)); $('lvList').scrollTop = 0; lvLoad(); });
    $('lvCountry').onchange = () => { localStorage.setItem('lvC', $('lvCountry').value); lvLoad(); };
    $('lvQ').oninput = () => lvRender(lvView === 'fav' ? lvFav() : (lvData[lvView + ':' + $('lvCountry').value] || []));
    $('twLiveBtn').onclick = () => { $('lvQ').value = ''; $('twLive').hidden = false; panelOpen($('twLive')); lvLoad(); };
    { const b = $('twPbBtn'); let t = null;   // نفس زر الاستغفار: لمسة تعد (إن فُعّلت) ومطوّل لتعيين أزرار المقود
      b.addEventListener('pointerdown', () => { t = setTimeout(() => { t = null; startSwcLearn(); }, 700); });
      b.addEventListener('pointerup', () => { if (t) { clearTimeout(t); t = null; if (S.pbTap) countUp('tap'); else toast('العدّ من أزرار المقود — اضغط مطولاً للتعيين، أو فعّل العدّ باللمس من نافذة الأزرار', 4000); } });
      b.addEventListener('pointerleave', () => { if (t) { clearTimeout(t); t = null; } });
      b.addEventListener('contextmenu', e => e.preventDefault()); }
    setInterval(() => {
      if (!isTw()) { if (moved) panelClose(); return; }
      const k = S.style + JSON.stringify(S.apps.slice(0, 6)); if (k !== dockKey) { dockKey = k; dock(); }
      const d = new Date(), h = d.getHours() % 12, m = d.getMinutes(), sc = d.getSeconds();
      player();
      $('twH').setAttribute('transform', `rotate(${h * 30 + m / 2} 150 150)`);
      $('twM').setAttribute('transform', `rotate(${m * 6 + sc / 10} 150 150)`);
      $('twS').setAttribute('transform', `rotate(${sc * 6} 150 150)`);
      $('twDay').textContent = $('day').textContent;
      // القوس حول الساعة: كم مضى من الوقت بين الصلاة السابقة والصلاة الجاية (يكتمل عند الأذان)
      if (!twPrayAt || Date.now() - twPrayAt > 20000) { twPrayAt = Date.now(); try {
        const now = new Date(), n = nextPrayer();
        let prev = null;
        for (const off of [-1, 0]) { const t = todayTimes(off); for (const q of PRAYERS) if (q.id !== 'sunrise' && t[q.id] <= now && (!prev || t[q.id] > prev)) prev = t[q.id]; }
        if (n && prev) {
          const pct = Math.max(0, Math.min(100, (now - prev) / (n.at - prev) * 100)), left = Math.max(0, Math.round((n.at - now) / 60000));
          $('twPrayArc').setAttribute('stroke-dasharray', pct.toFixed(2) + ' 100');
          $('twPrayArc').classList.toggle('near', left <= 15);
          const num = v => v.toLocaleString(S.digits === 'latn' ? 'en' : 'ar-u-nu-arab');
          $('twPrayTxt').textContent = n.name + ' بعد ' + (left >= 60 ? num(Math.floor(left / 60)) + ' س ' + num(left % 60) + ' د' : num(left) + ' د');
        }
      } catch (e) {} }
      $('twDate').textContent = ($('hijri').textContent || $('date').textContent);
      $('twSpeed').textContent = $('speed').textContent;
      $('twSpeed').classList.toggle('over', $('speed').classList.contains('over'));
      $('twRange').textContent = $('range').textContent; $('twRangeMini').textContent = $('range').textContent;
      const fp = Math.round(fuelPct());
      $('twFuelPct').textContent = fmtNum(fp);
      $('twFuel').setAttribute('stroke-dasharray', `${fp * 0.75} 100`);
      $('twFuel').classList.toggle('low', fp < 15);
      $('twGear').textContent = $('gearLetter').textContent;
      $('twTrip').textContent = $('trip').textContent;
      $('twTemp').textContent = live.coolant != null ? live.coolant + '°' : (live.batt != null ? live.batt.toFixed(1) + 'V' : '—');
      $('twPb').textContent = $('pbNum') ? $('pbNum').textContent : '0';
    }, 250);
  })();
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
  $('btnMirror').onclick = () => { if (!NATIVE || !Android.openMirror) return toast('على الشاشة فقط', 2000); Android.openMirror(); };
  $('btnAirplay').onclick = () => {
    if (!NATIVE || !Android.openAirplay) return toast('على الشاشة فقط', 2000);
    const r = Android.openAirplay();
    if (r === 'store') toast('ثبّت «AirPlay Receiver» من المتجر، ثم اضغط الزر مرة ثانية', 6000);
    else if (r === 'none') toast('ما في متجر على الشاشة — ثبّت io.github.jqssun.airplay من F-Droid', 6000);
  };
  $('btnEq').onclick = () => { if (!NATIVE || !Android.openEq) return toast('على الشاشة فقط', 2000); if (!Android.openEq()) toast('ما لقيت شاشة الإيكولايزر', 3000); };
  function musicAppLabel() { const b = $('sMusicApp'); if (b) b.textContent = (S.musicAppName || 'مشغل اللانشر') + ' — تغيير'; }
  musicAppLabel();
  $('sMusicApp').onclick = () => { if (!NATIVE) return toast('على الشاشة فقط', 2000); $('settings').close(); openDrawer('music'); };
  function openDrawer(pick) {
    const picking = typeof pick === 'number', music = pick === 'music';
    $('drawerTitle').textContent = music ? 'اختر مشغل الأغاني' : picking ? 'اختر تطبيقاً بدل «' + S.apps[pick].name + '»' : 'كل التطبيقات';
    const g = $('drawerGrid'); g.innerHTML = '';
    if (music) { const b = document.createElement('button'); b.className = 'app'; b.innerHTML = '<span class="ic" style="font-size:34px;display:flex;align-items:center;justify-content:center">🎵</span><span>مشغل اللانشر</span>';
      b.onclick = () => { $('drawer').close(); S.musicApp = 'internal'; S.musicAppName = 'مشغل اللانشر'; save(); musicAppLabel(); toast('مشغل الأغاني: مشغل اللانشر', 2500); }; g.appendChild(b); }
    getInstalled().forEach(x => {
      const b = document.createElement('button'); b.className = 'app';
      b.innerHTML = '<img class="ic real" alt="" loading="lazy"><span></span>';
      b.lastChild.textContent = x.name;
      b.onclick = () => {
        $('drawer').close();
        if (music) { S.musicApp = x.pkg; S.musicAppName = x.name; save(); musicAppLabel(); toast('مشغل الأغاني: ' + x.name, 2500); }
        else if (picking) { S.apps[pick] = { name: x.name, target: x.pkg, icon: x.name.slice(0, 1), color: '#37474f' }; save(); renderApps(); }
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
  const fields = { sCar: 'car', sTank: 'tank', sCons: 'cons', sLearn: 'learn', sLowRange: 'lowRange', sLimit: 'limit', sBeep: 'beep', sSpeedCal: 'speedCal', sTheme: 'theme', sAccent: 'accent', sGaugeMax: 'gaugeMax', sWake: 'wake', sDemo: 'demo', sDigits: 'digits', sHijri: 'hijri', sCarColor: 'carColor', sStyle: 'style', sVoice: 'voice', sZikr: 'zikr', sZikrIdle: 'zikrIdle', sZikrSound: 'zikrSound', sZikrStop: 'zikrStop', sVaMode: 'vaMode', sTwinColor: 'twinColor', sTwinLeft: 'twinLeft', sTwinViz: 'twinViz' };
  let snapshot;
  $('sCar').innerHTML = Object.entries(CARS).map(([k, c]) => `<option value="${k}">${c.name}</option>`).join('');
  $('sCar').onchange = () => { const P = CARS[$('sCar').value]; if (P) $('sTank').value = P.tank; };
  /* ---------- التحديث من داخل الإعدادات ---------- */
  const updFmt = n => fmtNum('1.0.' + n);
  let updPoll = null;
  function updRender() {
    if (!NATIVE || !Android.updStatus) return;
    let u; try { u = JSON.parse(Android.updStatus()); } catch (e) { return; }
    $('updCur').textContent = updFmt(u.cur);
    const st = $('updSt'), go = $('btnUpdGo');
    const has = u.latest > u.cur;
    $('btnSettings').classList.toggle('has-upd', has);
    $('tabUpd').classList.toggle('has-upd', has);
    go.hidden = !(has && ['available', 'error', 'ready', 'needperm'].includes(u.state));
    $('updBar').hidden = u.state !== 'downloading'; $('updFill').style.width = u.pct + '%';
    $('updNotes').hidden = !(has && u.notes); $('updNotes').textContent = u.notes || '';
    st.className = 'upd-st ' + u.state;
    st.textContent = {
      idle: 'اضغط «البحث عن تحديث»', checking: 'جاري البحث…',
      available: `يوجد إصدار جديد: ${updFmt(u.latest)} ✨`, uptodate: `لديك آخر إصدار ✅ (${updFmt(u.cur)})`,
      downloading: `جاري التنزيل… ${fmtNum(u.pct)}٪`, ready: 'تم التنزيل — اضغط «تثبيت» في النافذة',
      needperm: 'فعّل «السماح من هذا المصدر» ثم ارجع واضغط «تنزيل وتثبيت»',
      error: 'تعذّر: ' + (u.err || 'تحقق من الإنترنت'),
    }[u.state] || u.state;
    go.textContent = u.state === 'ready' || u.state === 'needperm' ? 'تثبيت' : 'تنزيل وتثبيت';
    const busy = u.state === 'checking' || u.state === 'downloading';
    $('btnUpdCheck').disabled = busy;
    if (!busy && updPoll) { clearInterval(updPoll); updPoll = null; }
  }
  function updWatch() { if (!updPoll) updPoll = setInterval(updRender, 500); updRender(); }
  if (NATIVE && Android.updCheck) {
    $('btnUpdCheck').onclick = () => { Android.updCheck(); updWatch(); };
    $('btnUpdGo').onclick = () => { Android.updInstall(); updWatch(); };
    document.querySelector('[data-tab="upd"]').addEventListener('click', updRender);
    window.addEventListener('focus', () => setTimeout(updRender, 300));   // بعد الرجوع من صفحة السماح
    const last = +localStorage.getItem('updAt') || 0;
    setTimeout(() => {   // فحص تلقائي (مرة كل 6 ساعات)، بصمت
      if (Date.now() - last > 6 * 3600e3) { localStorage.setItem('updAt', Date.now()); Android.updCheck(); }
      let n = 0; const iv = setInterval(() => { updRender(); if (++n > 40) clearInterval(iv); }, 1500);
    }, 20000);
  }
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
      let v = $('obdManual').value.replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).trim().toUpperCase().replace(/O/g, '0').replace(/[IL]/g, '1').replace(/[^0-9A-F]/g, '');   // تسامح مع O بدل الصفر والأرقام العربية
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
    live.src = 'DEMO'; live.heading = 45; live.alt = 32; live.coolant = 88; live.batt = 14.2; live.rpm = 2100;
    demoTimer = setInterval(() => {
      demoT += 0.5;
      const v = 70 + 45 * Math.sin(demoT / 6) + 10 * Math.sin(demoT / 1.7);
      live.rpm = 900 + v * 22; live.heading = (live.heading + 0.4) % 360;
      onMotion(Math.max(0, v), Math.max(0, v) * 0.5 / 3600, 0.5);
    }, 500);
  }

  /* ---------- البوصلة حول السيارة (السيارة ثابتة للأعلى والبوصلة تدور) ---------- */
  const DIR_LET = ['ش', 'ش ق', 'ق', 'ج ق', 'ج', 'ج غ', 'غ', 'ش غ'];
  function buildRose() {
    const g = $('rose'); if (!g || g.childNodes.length) return;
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
  // الطريق المضيء خلف السيارة: خطوط عرضية تتحرك حسب السرعة
  (() => {
    let h = '';
    for (let x = -6; x <= 6; x++) h += `<line x1="${150 + x * 9}" y1="0" x2="${150 + x * 60}" y2="100"/>`;
    $('roadGrid').innerHTML = h + '<g id="roadRows"></g>';
  })();
  let roadOff = 0;
  function drawRoad(dt) {
    roadOff = (roadOff + dt * Math.min(1.6, (live.speed || 0) / 60)) % 1;
    let rows = '', lane = '';
    for (let i = 0; i < 7; i++) {
      const t = (i + roadOff) / 7, y = 100 * t * t, w = 32 + (300 - 32) * t * t;
      rows += `<line x1="${(150 - w / 2).toFixed(1)}" y1="${y.toFixed(2)}" x2="${(150 + w / 2).toFixed(1)}" y2="${y.toFixed(2)}"/>`;
      if (i % 2 === 0) { const t2 = Math.min(1, (i + 0.9 + roadOff) / 7), y2 = 100 * t2 * t2, lw = 1 + 7 * t, lw2 = 1 + 7 * t2;
        lane += `<path d="M${150 - lw / 2} ${y} L${150 + lw / 2} ${y} L${150 + lw2 / 2} ${y2} L${150 - lw2 / 2} ${y2}Z"/>`; }
    }
    $('roadRows').innerHTML = rows; $('roadLane').innerHTML = lane;
  }
  let roseDeg = 0, lastFrame = performance.now();
  function frame(t) {
    const dt = Math.min(0.1, (t - lastFrame) / 1000); lastFrame = t;
    if (live.heading != null) {
      const diff = ((live.heading - roseDeg) % 360 + 540) % 360 - 180; // أقصر اتجاه للدوران
      if (Math.abs(diff) > 0.05) {
        roseDeg = (roseDeg + diff * Math.min(1, dt * 4) + 360) % 360;
        const dt8 = DIR_LET[Math.round(roseDeg / 45) % 8];
        if ($('dirTag').textContent !== dt8) $('dirTag').textContent = dt8;
      }
    }
    $('carWrap').classList.toggle('nohead', live.heading == null);
    drawRoad(dt);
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
    if (d.batt != null) live.batt = d.batt;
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
  const CLIPS = ['door_fl', 'door_fr', 'door_rl', 'door_rr', 'trunk', 'hood', 'belt_d', 'belt_p', 'handbrake', 'speed', 'fuel', 'heat', 'arrived', 'reroute',
    'pre_fajr', 'pre_dhuhr', 'pre_asr', 'pre_maghrib', 'pre_isha', 'adhan_fajr', 'adhan_dhuhr', 'adhan_asr', 'adhan_maghrib', 'adhan_isha', 'park_saved', 'dtc_found', 'zikr_chime'];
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
  const saidN = {};
  function alertIf(id, on, text, every, max) {
    if (!on) { wasOn[id] = false; saidN[id] = 0; return; }
    const now = Date.now();
    if ((!wasOn[id] || (every && now - (lastSaid[id] || 0) > every)) && !(max && (saidN[id] || 0) >= max)) {
      if (enabled(id)) say(text, id); lastSaid[id] = now; saidN[id] = (saidN[id] || 0) + 1; }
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
    alertIf('speed', over, 'تجاوزت السرعة المحددة، ' + S.limit + ' كيلومتر في الساعة', 12000, 2);   // مرتين فقط في كل تجاوز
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
          settings: { ...S, apps: undefined, home: S.home ? 'set' : undefined, plates: undefined, tomtomKey: S.tomtomKey ? 'set' : '', gmapsKey: S.gmapsKey ? 'set' : '' }, trip: T,   // ولا الموقع ولا اللوحة   // لا تُرسل المفاتيح أبداً (التقارير عامة)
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

  /* =====================================================================
     المزيد: الصلاة والقبلة • القرآن • المشاوير • مكاني • الفحص • HUD • اللوحة
     ===================================================================== */
  const pad2 = n => String(n).padStart(2, '0');
  const fmtNum = n => S.digits === 'latn' ? String(n) : String(n).replace(/\d/g, d => '٠١٢٣٤٥٦٧٨٩'[d]);
  const fmtT = d => d.toLocaleTimeString('ar-u-nu-' + (S.digits === 'latn' ? 'latn' : 'arab'), { hour: 'numeric', minute: '2-digit' });
  const fmtDur = sec => { const m = Math.round(sec / 60); return m < 60 ? fmtNum(m) + ' د' : fmtNum(Math.floor(m / 60)) + ':' + fmtNum(pad2(m % 60)) + ' س'; };
  const lastPos = () => {
    if (live.lat != null) return { lat: live.lat, lon: live.lon };
    try { const p = JSON.parse(localStorage.getItem('lastPos')); if (p && p.lat != null) return p; } catch (e) {}
    return null;
  };
  const kmBetween = (a, b) => hav(a, b);

  /* ---------- أوقات الصلاة (حساب فلكي بدون إنترنت) ---------- */
  const PRAYERS = [
    { id: 'fajr', name: 'الفجر' }, { id: 'sunrise', name: 'الشروق' }, { id: 'dhuhr', name: 'الظهر' },
    { id: 'asr', name: 'العصر' }, { id: 'maghrib', name: 'المغرب' }, { id: 'isha', name: 'العشاء' },
  ];
  const METHODS = {
    oman: { name: 'سلطنة عُمان (الفجر 18° • العشاء 18°)', fajr: 18, isha: 18 },
    umm: { name: 'أم القرى (الفجر 18.5° • العشاء 90 دقيقة)', fajr: 18.5, ishaMin: 90 },
    mwl: { name: 'رابطة العالم الإسلامي (18° • 17°)', fajr: 18, isha: 17 },
    egypt: { name: 'الهيئة المصرية (19.5° • 17.5°)', fajr: 19.5, isha: 17.5 },
  };
  const rad = d => d * Math.PI / 180, deg = r => r * 180 / Math.PI;
  function prayTimes(date, lat, lon) {
    const m = METHODS[S.prayMethod] || METHODS.oman;
    const y = date.getFullYear(), mo = date.getMonth() + 1, d = date.getDate();
    const tz = -new Date(y, mo - 1, d, 12).getTimezoneOffset() / 60;
    const A = Math.floor((14 - mo) / 12), Y = y + 4800 - A, M = mo + 12 * A - 3;
    const jd = d + Math.floor((153 * M + 2) / 5) + 365 * Y + Math.floor(Y / 4) - Math.floor(Y / 100) + Math.floor(Y / 400) - 32045 - lon / 360;
    const D = jd - 2451545.0;
    const g = rad((357.529 + 0.98560028 * D) % 360), q = (280.459 + 0.98564736 * D) % 360;
    const L = rad(q + 1.915 * Math.sin(g) + 0.020 * Math.sin(2 * g)), e = rad(23.439 - 0.00000036 * D);
    const RA = deg(Math.atan2(Math.cos(e) * Math.sin(L), Math.cos(L))) / 15;
    const decl = Math.asin(Math.sin(e) * Math.sin(L));
    let eqt = q / 15 - ((RA % 24) + 24) % 24; eqt = ((eqt + 12) % 24 + 24) % 24 - 12;
    const noon = 12 + tz - lon / 15 - eqt, la = rad(lat);
    const T = a => deg(Math.acos((-Math.sin(rad(a)) - Math.sin(decl) * Math.sin(la)) / (Math.cos(decl) * Math.cos(la)))) / 15;
    const asrA = -deg(Math.atan(1 / (1 + Math.tan(Math.abs(la - decl)))));
    const h = {
      fajr: noon - T(m.fajr), sunrise: noon - T(0.833), dhuhr: noon + 1 / 60, asr: noon + T(asrA),
      maghrib: noon + T(0.833) + 1 / 60, isha: m.ishaMin ? noon + T(0.833) + m.ishaMin / 60 : noon + T(m.isha),
    };
    const adj = S.prayAdj || {};
    const out = {};
    for (const k in h) {
      const mins = Math.round(h[k] * 60) + (+adj[k] || 0);
      out[k] = new Date(y, mo - 1, d, 0, mins, 0);
    }
    return out;
  }
  function todayTimes(offsetDays = 0) {
    const p = lastPos() || { lat: 23.588, lon: 58.383 };   // مسقط افتراضياً
    const d = new Date(); d.setDate(d.getDate() + offsetDays);
    return prayTimes(d, p.lat, p.lon);
  }
  function nextPrayer() {
    const now = new Date();
    for (const off of [0, 1]) {
      const t = todayTimes(off);
      for (const p of PRAYERS) if (p.id !== 'sunrise' && t[p.id] > now) return { ...p, at: t[p.id] };
    }
    return null;
  }
  const qiblaBearing = p => {
    const k = { lat: rad(21.422487), lon: rad(39.826206) }, a = { lat: rad(p.lat), lon: rad(p.lon) };
    const y = Math.sin(k.lon - a.lon), x = Math.cos(a.lat) * Math.tan(k.lat) - Math.sin(a.lat) * Math.cos(k.lon - a.lon);
    return (deg(Math.atan2(y, x)) + 360) % 360;
  };
  const praySaid = load('praySaid', {});
  function prayTick() {
    const np = nextPrayer(); const chip = $('prayChip');
    if (np && S.prayOn !== false) {
      const left = Math.max(0, Math.round((np.at - Date.now()) / 60000));
      chip.hidden = false;
      $('prayName').textContent = np.name + ' ' + fmtT(np.at);
      $('prayLeft').textContent = left < 60 ? 'بعد ' + fmtNum(left) + ' د' : 'بعد ' + fmtNum(Math.floor(left / 60)) + ':' + fmtNum(pad2(left % 60));
      chip.classList.toggle('soon', left <= 10);
    } else chip.hidden = true;
    if (S.prayOn === false || S.prayVoice === false) return;
    const now = Date.now(), t = todayTimes(0), day = new Date().toDateString();
    for (const p of PRAYERS) {
      if (p.id === 'sunrise') continue;
      const at = t[p.id].getTime();
      const pre = at - 10 * 60000;
      if (now >= pre && now < pre + 90000 && praySaid[day + p.id + 'pre'] !== 1) { praySaid[day + p.id + 'pre'] = 1; say('باقي عشر دقائق على أذان ' + p.name, 'pre_' + p.id); toast('🕌 باقي عشر دقائق على أذان ' + p.name); }
      if (now >= at && now < at + 90000 && praySaid[day + p.id] !== 1) { praySaid[day + p.id] = 1; say('حان الآن موعد أذان ' + p.name, 'adhan_' + p.id); toast('🕌 حان الآن موعد أذان ' + p.name); }
    }
    for (const k in praySaid) if (!k.startsWith(day)) delete praySaid[k];
    localStorage.setItem('praySaid', JSON.stringify(praySaid));
  }
  function renderPray() {
    const t = todayTimes(0), np = nextPrayer(), now = new Date();
    $('prayList').innerHTML = PRAYERS.map(p => `<div class="pray-row${np && np.id === p.id && t[p.id] > now ? ' next' : ''}${t[p.id] < now ? ' past' : ''}"><span>${p.name}</span><b>${fmtT(t[p.id])}</b></div>`).join('');
    const p = lastPos();
    $('prayWhere').textContent = p ? (live.lat != null ? 'حسب موقعك الحالي' : 'حسب آخر موقع معروف') : 'الموقع غير معروف — مسقط افتراضياً';
    $('prayMethod').value = S.prayMethod || 'oman';
    $('prayOn').checked = S.prayOn !== false; $('prayVoice').checked = S.prayVoice !== false;
    drawQibla();
  }
  function drawQibla() {
    const p = lastPos(); if (!p) { $('qiblaTxt').textContent = 'حدد الموقع أولاً'; return; }
    const q = qiblaBearing(p), h = live.heading;
    const rel = h == null ? q : ((q - h) % 360 + 360) % 360;
    $('qiblaNeedle').setAttribute('transform', `rotate(${rel})`);
    $('qiblaN').setAttribute('transform', `rotate(${h == null ? 0 : -h})`);
    $('qiblaTxt').textContent = h == null
      ? `القبلة ${fmtNum(Math.round(q))}° من الشمال (${dirName(q)}) — تحرّك قليلاً ليُعرض الاتجاه بالنسبة للسيارة`
      : (rel < 10 || rel > 350 ? '✔ القبلة أمامك مباشرة' : `القبلة ${rel < 180 ? 'على يمينك' : 'على يسارك'} بزاوية ${fmtNum(Math.round(rel < 180 ? rel : 360 - rel))}°`);
  }

  /* ---------- رسالة مؤقتة ---------- */
  let toastT = null;
  function toast(t, ms = 6000) { const el = $('toast'); el.textContent = t; el.hidden = false; clearTimeout(toastT); toastT = setTimeout(() => el.hidden = true, ms); }

  /* ---------- المشاوير ومكان الوقوف ---------- */
  let TRIPS = (() => { try { return JSON.parse(localStorage.getItem('trips')) || []; } catch (e) { return []; } })();
  let CUR = (() => { try { return JSON.parse(localStorage.getItem('curTrip')); } catch (e) { return null; } })();
  let PARK = (() => { try { return JSON.parse(localStorage.getItem('park')); } catch (e) { return null; } })();
  const saveTrips = () => localStorage.setItem('trips', JSON.stringify(TRIPS));
  const savePark = () => localStorage.setItem('park', JSON.stringify(PARK));
  let lastTDist = T.dist, lastTDrive = T.drive;
  const IDLE_END = 10 * 60000;   // توقف 10 دقائق = نهاية المشوار (لا تُقسَم إشارات المرور الطويلة)
  function endTrip(at) {
    const c = CUR; CUR = null; localStorage.removeItem('curTrip');
    if (!c) return;
    const to = c.to || lastPos();
    if (to) { PARK = { lat: to.lat, lon: to.lon, at, auto: true, note: (PARK && PARK.keepNote) ? PARK.note : '' }; savePark(); }
    if (c.dist < 0.3) return;
    TRIPS.unshift({ id: c.start, start: c.start, end: at, dist: +c.dist.toFixed(2), drive: Math.round(c.drive), max: Math.round(c.max), from: c.from, to, car: S.car, fuel: +(c.dist * S.cons / 100).toFixed(2), star: false, name: '' });
    const keep = [], plain = TRIPS.filter(t => !t.star);
    TRIPS = TRIPS.filter(t => t.star || plain.indexOf(t) < 80);
    saveTrips();
  }
  function tripTick() {
    const now = Date.now();
    const lastAlive = +localStorage.getItem('aliveAt') || now;
    // الجهاز كان نائماً (أُطفئت السيارة): أنهِ المشوار عند آخر لحظة كان فيها يعمل
    if (CUR && now - lastAlive > 3 * 60000) endTrip(lastAlive);
    localStorage.setItem('aliveAt', now);
    let dd = T.dist - lastTDist, dt = T.drive - lastTDrive; lastTDist = T.dist; lastTDrive = T.drive;
    if (dd < 0 || dd > 5) dd = 0; if (dt < 0 || dt > 60) dt = 0;   // تصفير العداد يدوياً
    const moving = (live.speed || 0) > 8;
    if (moving && !CUR) { CUR = { start: now, from: lastPos(), dist: 0, drive: 0, max: 0, lastMove: now }; }
    if (CUR) {
      CUR.dist += dd; CUR.drive += dt; CUR.max = Math.max(CUR.max, live.speed || 0);
      if (moving) CUR.lastMove = now;
      const p = lastPos(); if (p) CUR.to = p;
      if (!moving && now - CUR.lastMove > IDLE_END) endTrip(CUR.lastMove);
      else localStorage.setItem('curTrip', JSON.stringify(CUR));
    }
  }
  function renderTrips() {
    const box = $('tripList');
    const cur = CUR ? `<div class="trip cur"><div class="trip-h"><b>🚗 المشوار الحالي</b><span>منذ ${fmtT(new Date(CUR.start))}</span></div><div class="trip-s"><span>${fmtNum(CUR.dist.toFixed(1))} كم</span><span>${fmtDur(CUR.drive)}</span><span>أقصى ${fmtNum(Math.round(CUR.max))}</span></div></div>` : '';
    if (!TRIPS.length) { box.innerHTML = cur + '<p class="hint">لا توجد مشاوير محفوظة بعد. يُسجَّل كل مشوار تلقائياً من تحرّك السيارة حتى إطفائها.</p>'; return; }
    const week = TRIPS.filter(t => Date.now() - t.start < 7 * 864e5);
    const sum = week.reduce((a, t) => a + t.dist, 0);
    box.innerHTML = cur + `<div class="trip-sum">آخر 7 أيام: <b>${fmtNum(week.length)}</b> مشوار • <b>${fmtNum(sum.toFixed(0))}</b> كم • وقود تقريبي <b>${fmtNum(week.reduce((a, t) => a + t.fuel, 0).toFixed(1))}</b> لتر</div>` +
      TRIPS.map((t, i) => {
        const d = new Date(t.start), avg = t.drive > 30 ? Math.round(t.dist / (t.drive / 3600)) : 0;
        return `<div class="trip${t.star ? ' star' : ''}" data-i="${i}">
          <div class="trip-h"><b>${t.star ? '⭐ ' : ''}${t.name ? escapeHtml(t.name) : d.toLocaleDateString('ar-u-nu-' + (S.digits === 'latn' ? 'latn' : 'arab'), { weekday: 'long', day: 'numeric', month: 'short' })}</b><span>${fmtT(d)} ← ${fmtT(new Date(t.end))}</span></div>
          <div class="trip-s"><span>${fmtNum(t.dist.toFixed(1))} كم</span><span>${fmtDur(t.drive)}</span><span>متوسط ${fmtNum(avg)}</span><span>أقصى ${fmtNum(t.max)}</span><span>⛽ ${fmtNum(t.fuel.toFixed(1))} ل</span></div>
          <div class="trip-b"><button type="button" class="btn ghost sm" data-a="star">${t.star ? 'إلغاء الحفظ' : '⭐ احفظه'}</button>${t.from ? '<button type="button" class="btn ghost sm" data-a="back">↩ ارجع للبداية</button>' : ''}${t.to ? '<button type="button" class="btn ghost sm" data-a="go">➜ رح للنهاية</button>' : ''}<button type="button" class="btn ghost sm" data-a="del">🗑</button></div>
        </div>`;
      }).join('');
  }
  function escapeHtml(s) { return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
  $('tripList').addEventListener('click', e => {
    const b = e.target.closest('button[data-a]'); if (!b) return;
    const i = +b.closest('.trip').dataset.i, t = TRIPS[i]; if (!t) return;
    const a = b.dataset.a;
    if (a === 'star') { if (!t.star) { const n = prompt('اسم للمشوار (اختياري) مثل «الدوام» أو «بيت الأهل»:', t.name || ''); if (n === null) return; t.name = n.trim().slice(0, 40); } t.star = !t.star; saveTrips(); renderTrips(); }
    else if (a === 'del') { if (confirm('حذف هذا المشوار؟')) { TRIPS.splice(i, 1); saveTrips(); renderTrips(); } }
    else if (a === 'back' || a === 'go') { const p = a === 'back' ? t.from : t.to; $('moreDlg').close(); startNav({ lat: p.lat, lon: p.lon, name: (t.name || 'المشوار') + (a === 'back' ? ' (البداية)' : '') }); }
  });
  function renderPark() {
    const box = $('parkInfo');
    if (!PARK) { box.innerHTML = '<p class="hint">لا يوجد موقف محفوظ. يُحفظ تلقائياً عند إطفاء السيارة، أو اضغط «احفظ مكاني الآن».</p>'; $('parkGo').disabled = $('parkMaps').disabled = true; return; }
    const p = lastPos(), dist = p ? kmBetween(p, PARK) : null, ago = Math.round((Date.now() - PARK.at) / 60000);
    box.innerHTML = `<div class="park-big">🅿️</div><div><b>${PARK.auto ? 'حُفظ تلقائياً عند الوقوف' : 'حفظته بنفسك'}</b><br>
      <span class="hint">${new Date(PARK.at).toLocaleString('ar-u-nu-' + (S.digits === 'latn' ? 'latn' : 'arab'), { weekday: 'long', hour: 'numeric', minute: '2-digit' })} • قبل ${fmtDur(ago * 60)}${dist != null ? ' • يبعد ' + (dist < 1 ? fmtNum(Math.round(dist * 1000)) + ' م' : fmtNum(dist.toFixed(1)) + ' كم') : ''}</span></div>`;
    $('parkNote').value = PARK.note || '';
    $('parkGo').disabled = $('parkMaps').disabled = false;
  }
  $('parkNow').onclick = () => {
    const p = lastPos(); if (!p) return alert('انتظر تحديد الموقع أولاً');
    PARK = { lat: p.lat, lon: p.lon, at: Date.now(), auto: false, note: $('parkNote').value.trim() }; savePark(); renderPark();
    say('تم حفظ موقف السيارة', 'park_saved');
  };
  $('parkNote').onchange = () => { if (PARK) { PARK.note = $('parkNote').value.trim().slice(0, 60); savePark(); } };
  $('parkGo').onclick = () => { if (!PARK) return; $('moreDlg').close(); startNav({ lat: PARK.lat, lon: PARK.lon, name: 'موقف السيارة' }); };
  $('parkMaps').onclick = () => { if (!PARK) return; const q = PARK.lat + ',' + PARK.lon; launch(NATIVE ? `intent:google.navigation:q=${q}&mode=w#Intent;package=com.google.android.apps.maps;end` : `https://www.google.com/maps/dir/?api=1&destination=${q}&travelmode=walking`); };

  /* ---------- لوحة السيارة ---------- */
  const AR2EN = { 'أ': 'A', 'ا': 'A', 'ب': 'B', 'ح': 'H', 'د': 'D', 'ر': 'R', 'س': 'S', 'ص': 'S', 'ط': 'T', 'ع': 'A', 'ق': 'Q', 'ك': 'K', 'ل': 'L', 'م': 'M', 'ن': 'N', 'هـ': 'H', 'ه': 'H', 'و': 'W', 'ي': 'Y', 'ى': 'Y', 'ج': 'J', 'ز': 'Z', 'ف': 'F', 'ت': 'T', 'خ': 'K', 'ذ': 'D', 'ش': 'S', 'ض': 'D', 'ظ': 'Z', 'غ': 'G' };
  function plateOf() { return (S.plates || {})[S.car] || null; }
  function renderPlate() {
    const p = plateOf(), g = $('omPlate');
    if (!p || !p.num) { g.hidden = true; $('twPlateBox').innerHTML = ''; return; }
    const ar = (p.ar || '').trim(), en = (p.en || ar.split(/\s+/).map(c => AR2EN[c] || '').join('')).toUpperCase();
    $('plNumT').textContent = p.num; $('plArT').textContent = ar.replace(/\s+/g, ''); $('plEnT').textContent = en.replace(/\s+/g, '');
    g.hidden = false;
    $('twPlateBox').innerHTML = g.outerHTML.replace(/\sid="[^"]*"/g, '');   // نفس اللوحة على سيارة «دائرتين/أجنحة»
  }
  function fillPlateForm() { const p = plateOf() || {}; $('plNum').value = p.num || ''; $('plAr').value = p.ar || ''; $('plEn').value = p.en || ''; $('plCar').textContent = CARS[S.car].name; }
  $('plSave').onclick = () => {
    const num = $('plNum').value.replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/\D/g, '').slice(0, 6);
    S.plates = S.plates || {};
    S.plates[S.car] = { num, ar: $('plAr').value.trim().slice(0, 6), en: $('plEn').value.trim().toUpperCase().replace(/[^A-Z ]/g, '').slice(0, 6) };
    save(); renderPlate(); toast('تم حفظ اللوحة', 2500);
  };

  /* ---------- القرآن الكريم ---------- */
  const SURAHS = 'الفاتحة،البقرة،آل عمران،النساء،المائدة،الأنعام،الأعراف،الأنفال،التوبة،يونس،هود،يوسف،الرعد،إبراهيم،الحجر،النحل،الإسراء،الكهف،مريم،طه،الأنبياء،الحج،المؤمنون،النور،الفرقان،الشعراء،النمل،القصص،العنكبوت،الروم،لقمان،السجدة،الأحزاب،سبأ،فاطر،يس،الصافات،ص،الزمر،غافر،فصلت،الشورى،الزخرف،الدخان،الجاثية،الأحقاف،محمد،الفتح،الحجرات،ق،الذاريات،الطور،النجم،القمر،الرحمن،الواقعة،الحديد،المجادلة،الحشر،الممتحنة،الصف،الجمعة،المنافقون،التغابن،الطلاق،التحريم،الملك،القلم،الحاقة،المعارج،نوح،الجن،المزمل،المدثر،القيامة،الإنسان،المرسلات،النبأ،النازعات،عبس،التكوير،الانفطار،المطففين،الانشقاق،البروج،الطارق،الأعلى،الغاشية،الفجر،البلد،الشمس،الليل،الضحى،الشرح،التين،العلق،القدر،البينة،الزلزلة،العاديات،القارعة،التكاثر،العصر،الهمزة،الفيل،قريش،الماعون،الكوثر،الكافرون،النصر،المسد،الإخلاص،الفلق،الناس'.split('،');
  // قرّاء احتياطيون إن تعذّر جلب القائمة من mp3quran.net
  const RECITERS_FALLBACK = [
    { name: 'مشاري العفاسي', server: 'https://server8.mp3quran.net/afs/' },
    { name: 'عبدالباسط عبدالصمد (مرتل)', server: 'https://server7.mp3quran.net/basit/' },
    { name: 'محمد صديق المنشاوي', server: 'https://server10.mp3quran.net/minsh/' },
    { name: 'ماهر المعيقلي', server: 'https://server12.mp3quran.net/maher/' },
    { name: 'سعد الغامدي', server: 'https://server7.mp3quran.net/s_gmd/' },
    { name: 'عبدالرحمن السديس', server: 'https://server11.mp3quran.net/sds/' },
    { name: 'سعود الشريم', server: 'https://server7.mp3quran.net/shur/' },
  ];
  const FEATURED = ['العفاسي', 'عبدالباسط', 'المنشاوي', 'المعيقلي', 'الغامدي', 'السديس', 'الشريم', 'الدوسري', 'العجمي', 'فارس عباد', 'القطامي', 'الحصري', 'البنا', 'الطبلاوي', 'الجهني', 'الشاطري', 'هزاع البلوشي', 'إسلام صبحي'];
  let RECITERS = (() => { try { const r = JSON.parse(localStorage.getItem('reciters')); if (r && r.list && r.list.length) return r.list; } catch (e) {} return RECITERS_FALLBACK; })();
  async function loadReciters() {
    try {
      const c = JSON.parse(localStorage.getItem('reciters') || 'null');
      if (c && Date.now() - c.at < 7 * 864e5 && c.list.length > 10) return;
      const r = await fetch('https://mp3quran.net/api/v3/reciters?language=ar'); const j = await r.json();
      const list = [];
      for (const x of j.reciters || []) for (const m of x.moshaf || []) {
        if (!/^https:\/\//.test(m.server || '')) continue;
        if (m.surah_total < 114 && !/حفص/.test(m.name || '')) continue;
        list.push({ name: x.name + (x.moshaf.length > 1 ? ' — ' + (m.name || '').replace(/ - .*$/, '') : ''), server: m.server, surahs: m.surah_list, total: m.surah_total });
      }
      const rank = n => { const i = FEATURED.findIndex(f => n.includes(f)); return i < 0 ? 999 : i; };
      list.sort((a, b) => rank(a.name) - rank(b.name) || a.name.localeCompare(b.name, 'ar'));
      if (list.length > 10) { RECITERS = list; localStorage.setItem('reciters', JSON.stringify({ at: Date.now(), list })); fillReciters(); }
    } catch (e) {}
  }
  function fillReciters() {
    const sel = $('qReciter'), cur = S.qReciter || RECITERS[0].server;
    sel.innerHTML = RECITERS.map(r => `<option value="${escapeHtml(r.server)}">${escapeHtml(r.name)}</option>`).join('');
    sel.value = RECITERS.some(r => r.server === cur) ? cur : RECITERS[0].server;
  }
  const reciter = () => RECITERS.find(r => r.server === $('qReciter').value) || RECITERS[0];
  const hasSurah = (r, n) => !r.surahs || r.surahs.split(',').includes(String(n));
  function renderSurahs() {
    const q = $('qSearch').value.trim(), r = reciter();
    $('qGrid').innerHTML = SURAHS.map((n, i) => (!q || n.includes(q) || String(i + 1) === q) && hasSurah(r, i + 1)
      ? `<button type="button" class="q-s" data-n="${i + 1}"><i>${fmtNum(i + 1)}</i>${n}</button>` : '').join('');
  }
  let qAudio = null, qList = [], qIdx = 0;
  function qPlay(from, all) {
    const r = reciter(); S.qReciter = r.server; save();
    const nums = all ? SURAHS.map((_, i) => i + 1).filter(n => n >= from && hasSurah(r, n)) : [from];
    const urls = nums.map(n => r.server + String(n).padStart(3, '0') + '.mp3');
    const titles = nums.map(n => 'سورة ' + SURAHS[n - 1] + ' — ' + r.name.replace(/ — .*/, ''));
    if (NATIVE && Android.quranPlay) { Android.quranPlay(JSON.stringify(urls), JSON.stringify(titles), 0); }
    else {
      qList = urls.map((u, i) => ({ u, t: titles[i] })); qIdx = 0;
      if (!qAudio) { qAudio = new Audio(); qAudio.onended = () => { if (++qIdx < qList.length) { qAudio.src = qList[qIdx].u; qAudio.play(); } }; }
      qAudio.src = qList[0].u; qAudio.play().catch(() => {});
    }
    setTimeout(qStatus, 300);
  }
  function qCmd(c) {
    if (NATIVE && Android.quranCmd) return Android.quranCmd(c);
    if (!qAudio) return;
    if (c === 'pause') qAudio.pause(); else if (c === 'resume') qAudio.play();
    else if (c === 'stop') { qAudio.pause(); qList = []; }
    else if (c === 'next' && qIdx + 1 < qList.length) { qAudio.src = qList[++qIdx].u; qAudio.play(); }
    else if (c === 'prev' && qIdx > 0) { qAudio.src = qList[--qIdx].u; qAudio.play(); }
  }
  function qStatus() {
    let s;
    if (NATIVE && Android.quranStatus) { try { s = JSON.parse(Android.quranStatus()); } catch (e) { return; } }
    else s = qAudio && qList.length ? { state: qAudio.paused ? 'pause' : 'play', title: qList[qIdx].t, pos: qAudio.currentTime * 1000, dur: (qAudio.duration || 0) * 1000, idx: qIdx, count: qList.length } : { state: 'stop' };
    const on = s.state !== 'stop';
    $('qBar').hidden = !on; $('qChip').hidden = !on;
    if (!on) return;
    $('qTitle').textContent = s.title + (s.count > 1 ? ` (${fmtNum(s.idx + 1)}/${fmtNum(s.count)})` : '');
    $('qChipName').textContent = (s.title || '').replace(/^سورة /, '').replace(/ — .*/, '');
    $('qPP').textContent = s.state === 'play' || s.state === 'loading' ? '⏸' : '▶';
    $('qState').textContent = s.state === 'loading' ? 'جاري التحميل…' : s.state === 'error' ? 'تعذّر التشغيل — تأكد من الإنترنت' : '';
    $('qProg').style.width = s.dur ? (s.pos / s.dur * 100) + '%' : '0';
  }
  setInterval(() => { if ($('moreDlg').open || !$('qChip').hidden) qStatus(); }, 1000);
  setTimeout(qStatus, 1500);
  $('qGrid').addEventListener('click', e => { const b = e.target.closest('.q-s'); if (b) qPlay(+b.dataset.n, $('qContinue').checked); });
  $('qSearch').oninput = renderSurahs;
  $('qReciter').onchange = () => { S.qReciter = $('qReciter').value; save(); renderSurahs(); };
  $('qAll').onclick = () => qPlay(1, true);
  $('qPP').onclick = () => qCmd($('qPP').textContent === '⏸' ? 'pause' : 'resume');
  $('qNext').onclick = () => qCmd('next'); $('qPrev').onclick = () => qCmd('prev');
  $('qStop').onclick = () => { qCmd('stop'); setTimeout(qStatus, 300); };
  $('qChip').onclick = () => openMore('quran');

  /* ---------- الفحص: أكواد الأعطال ---------- */
  const DTC_TXT = {
    P0100: 'حساس تدفق الهواء (MAF) — خلل في الدائرة', P0101: 'حساس تدفق الهواء (MAF) — قراءة غير منطقية', P0102: 'حساس تدفق الهواء — إشارة منخفضة', P0103: 'حساس تدفق الهواء — إشارة مرتفعة',
    P0106: 'حساس ضغط المنفولد (MAP) — قراءة غير منطقية', P0110: 'حساس حرارة هواء السحب — خلل', P0115: 'حساس حرارة المحرك — خلل في الدائرة', P0117: 'حساس حرارة المحرك — إشارة منخفضة', P0118: 'حساس حرارة المحرك — إشارة مرتفعة',
    P0120: 'حساس دواسة/بوابة الوقود (TPS) — خلل', P0121: 'حساس بوابة الوقود — قراءة غير منطقية', P0125: 'المحرك لا يصل لحرارة التشغيل بسرعة (ثرموستات غالباً)', P0128: 'الثرموستات — حرارة المحرك أقل من المطلوب',
    P0130: 'حساس الأكسجين (بنك 1 حساس 1) — خلل', P0131: 'حساس الأكسجين B1S1 — جهد منخفض', P0132: 'حساس الأكسجين B1S1 — جهد مرتفع', P0133: 'حساس الأكسجين B1S1 — استجابة بطيئة', P0134: 'حساس الأكسجين B1S1 — لا نشاط',
    P0135: 'سخّان حساس الأكسجين B1S1 — خلل', P0136: 'حساس الأكسجين (بعد الدبة) B1S2 — خلل', P0137: 'حساس الأكسجين B1S2 — جهد منخفض', P0138: 'حساس الأكسجين B1S2 — جهد مرتفع', P0141: 'سخّان حساس الأكسجين B1S2 — خلل',
    P0150: 'حساس الأكسجين (بنك 2 حساس 1) — خلل', P0155: 'سخّان حساس الأكسجين B2S1 — خلل', P0161: 'سخّان حساس الأكسجين B2S2 — خلل',
    P0171: 'خليط فقير (هواء زائد) — بنك 1: تسريب هواء أو حساس MAF أو ضعف ضغط البنزين', P0172: 'خليط غني (بنزين زائد) — بنك 1', P0174: 'خليط فقير — بنك 2', P0175: 'خليط غني — بنك 2',
    P0200: 'دائرة البخاخات — خلل', P0201: 'بخاخ السلندر 1 — خلل في الدائرة', P0202: 'بخاخ السلندر 2 — خلل', P0203: 'بخاخ السلندر 3 — خلل', P0204: 'بخاخ السلندر 4 — خلل', P0230: 'دائرة مضخة البنزين — خلل',
    P0300: 'تقطيع (احتراق غير منتظم) في عدة سلندرات — بواجي/كويلات غالباً', P0301: 'تقطيع في السلندر 1', P0302: 'تقطيع في السلندر 2', P0303: 'تقطيع في السلندر 3', P0304: 'تقطيع في السلندر 4',
    P0305: 'تقطيع في السلندر 5', P0306: 'تقطيع في السلندر 6', P0307: 'تقطيع في السلندر 7', P0308: 'تقطيع في السلندر 8',
    P0325: 'حساس الصفع (Knock) — خلل', P0335: 'حساس عمود الكرنك — خلل', P0340: 'حساس عمود الكامات — خلل', P0341: 'حساس عمود الكامات — قراءة غير منطقية',
    P0351: 'كويل الإشعال A — خلل', P0352: 'كويل الإشعال B — خلل', P0353: 'كويل الإشعال C — خلل', P0354: 'كويل الإشعال D — خلل',
    P0400: 'نظام تدوير العادم (EGR) — خلل', P0401: 'تدفق EGR غير كافٍ', P0402: 'تدفق EGR زائد',
    P0420: 'كفاءة الدبة (المحول الحفاز) أقل من الحد — بنك 1', P0430: 'كفاءة الدبة أقل من الحد — بنك 2',
    P0440: 'نظام أبخرة الوقود (EVAP) — خلل', P0441: 'نظام EVAP — تدفق غير صحيح', P0442: 'تسريب صغير في نظام EVAP (غطاء البنزين غالباً)', P0446: 'صمام تهوية EVAP — خلل',
    P0455: 'تسريب كبير في نظام EVAP — تأكد من إحكام غطاء البنزين', P0456: 'تسريب صغير جداً في نظام EVAP',
    P0500: 'حساس سرعة السيارة — خلل', P0505: 'نظام التحكم بالسلانسيه (IAC) — خلل', P0506: 'السلانسيه أقل من المطلوب', P0507: 'السلانسيه أعلى من المطلوب',
    P0562: 'جهد النظام منخفض (البطارية/الدينمو)', P0563: 'جهد النظام مرتفع', P0600: 'خلل اتصال داخل كمبيوتر المحرك', P0606: 'كمبيوتر المحرك — خلل داخلي',
    P0700: 'نظام القير — يوجد عطل مخزّن في كمبيوتر القير', P0705: 'حساس وضع القير — خلل', P0715: 'حساس سرعة دخول القير — خلل', P0720: 'حساس سرعة خروج القير — خلل',
    P0730: 'نسبة القير غير صحيحة', P0740: 'قفل محوّل العزم — خلل', P0741: 'قفل محوّل العزم — أداء ضعيف أو عالق', P0750: 'سلونويد التبديل A — خلل', P0755: 'سلونويد التبديل B — خلل',
    P2195: 'حساس الأكسجين B1S1 — يشير لخليط فقير باستمرار', P2196: 'حساس الأكسجين B1S1 — يشير لخليط غني باستمرار', P2135: 'تعارض بين حساسي بوابة الوقود', P2138: 'تعارض بين حساسي دواسة البنزين',
  };
  const DTC_FAM = [
    [/^P00/, 'خليط الوقود والهواء والانبعاثات'], [/^P01/, 'قياس الوقود والهواء'], [/^P02/, 'البخاخات ودائرة الوقود'], [/^P03/, 'الإشعال والتقطيع'],
    [/^P04/, 'أنظمة الانبعاثات'], [/^P05/, 'السرعة والسلانسيه'], [/^P06/, 'كمبيوتر المحرك ومخارجه'], [/^P0[789]/, 'القير (ناقل الحركة)'],
    [/^P0A|^P3/, 'نظام الهايبرد / خاص'], [/^P1/, 'كود خاص بالشركة المصنّعة (محرك)'], [/^P2/, 'المحرك والانبعاثات'], [/^C/, 'الهيكل (فرامل ABS / تعليق / توجيه)'],
    [/^B/, 'البدي (وسائد هوائية / إضاءة / أبواب)'], [/^U/, 'شبكة الاتصال بين وحدات السيارة'],
  ];
  const dtcText = c => DTC_TXT[c] || ('خلل في ' + ((DTC_FAM.find(f => f[0].test(c)) || [0, 'نظام غير محدد'])[1]) + ' — يحتاج فحص في الورشة');
  let dtcPoll = null, dtcLast = (() => { try { return JSON.parse(localStorage.getItem('dtcLast')); } catch (e) { return null; } })();
  function renderDtc(msg) {
    const st = NATIVE && Android.obdState ? Android.obdState() : 'off';
    $('dtcObd').textContent = st === 'on' ? '🟢 قطعة OBD متصلة' : st === 'wait' ? '🟡 جاري الاتصال بقطعة OBD…' : '🔴 قطعة OBD غير متصلة — اربطها من الإعدادات';
    $('dtcScan').disabled = $('dtcClear').disabled = st !== 'on' || !!dtcPoll;
    if (msg) { $('dtcOut').innerHTML = `<p class="hint">${msg}</p>`; return; }
    if (!dtcLast) { $('dtcOut').innerHTML = '<p class="hint">اضغط «افحص الآن» لقراءة أكواد الأعطال من كمبيوتر السيارة.</p>'; return; }
    const d = dtcLast, all = [...d.stored.map(c => [c, 'مخزّن']), ...d.pending.filter(c => !d.stored.includes(c)).map(c => [c, 'معلّق'])];
    $('dtcOut').innerHTML = `<div class="dtc-mil ${d.mil ? 'on' : ''}"><span class="eng">⚙</span>${d.mil ? 'لمبة فحص المحرك <b>مضاءة</b>' : 'لمبة فحص المحرك مطفأة'}<small>آخر فحص ${fmtT(new Date(d.at))}</small></div>` +
      (all.length ? all.map(([c, k]) => `<div class="dtc"><b dir="ltr">${c}</b><span>${dtcText(c)}</span><i>${k}</i></div>`).join('')
        : '<p class="dtc-ok">✔ لا توجد أكواد أعطال — السيارة سليمة</p>') +
      (all.length ? '<p class="hint">«معلّق» = ظهر مرة ولم يتأكد بعد. المسح يطفئ اللمبة فقط، وإذا بقي العطل سترجع.</p>' : '');
  }
  function dtcRun(clear) {
    if (!(NATIVE && Android.obdDtcStart)) return renderDtc('الفحص يعمل في شاشة السيارة فقط');
    Android.obdDtcStart(!!clear); renderDtc(clear ? 'جاري مسح الأكواد…' : 'جاري الفحص… (حتى 30 ثانية)');
    let n = 0;
    dtcPoll = setInterval(() => {
      const r = Android.dtcResult();
      if (r === '...' && ++n < 40) return;
      clearInterval(dtcPoll); dtcPoll = null;
      if (clear) { if (r === 'ok') { dtcLast = null; localStorage.removeItem('dtcLast'); toast('تم مسح الأكواد', 3000); setTimeout(() => dtcRun(false), 1500); } else renderDtc('تعذّر المسح: ' + escapeHtml(r)); return; }
      try { const d = JSON.parse(r); d.at = Date.now(); dtcLast = d; localStorage.setItem('dtcLast', JSON.stringify(d)); renderDtc(); dtcAlert(d); }
      catch (e) { renderDtc('تعذّر القراءة: ' + escapeHtml(r)); }
    }, 1000);
  }
  function dtcAlert(d) {
    const key = [...d.stored].sort().join(',');
    if ((d.stored.length || d.mil) && key !== localStorage.getItem('dtcSaid')) {
      localStorage.setItem('dtcSaid', key);
      say('تنبيه، توجد أكواد أعطال في المحرك', 'dtc_found'); toast('🔧 توجد أكواد أعطال في المحرك — افتح «المزيد ← الفحص»', 10000);
    }
    if (!d.stored.length && !d.mil) localStorage.removeItem('dtcSaid');
  }
  $('dtcScan').onclick = () => dtcRun(false);
  $('dtcClear').onclick = () => { if (confirm('مسح أكواد الأعطال وإطفاء لمبة المحرك؟\nلا تمسحها قبل ما تعرف السبب — إذا العطل باقي بترجع.')) dtcRun(true); };
  // فحص تلقائي مرة واحدة بعد اتصال OBD في كل تشغيل
  let dtcAuto = false;
  setInterval(() => {
    if (dtcAuto || dtcPoll || !(NATIVE && Android.obdState && Android.obdDtcStart)) return;
    if (Android.obdState() === 'on') { dtcAuto = true; setTimeout(() => { if (!dtcPoll) dtcRun(false); }, 20000); }
  }, 10000);

  /* ---------- نافذة «المزيد» ---------- */
  function openMore(tab) {
    const d = $('moreDlg'); if (!d.open) d.showModal();
    showTab(tab || (S.moreTab !== 'hud' && S.moreTab) || 'pray');
  }
  function showTab(tab) {
    S.moreTab = tab; save();
    document.querySelectorAll('#moreTabs button').forEach(b => b.classList.toggle('on', b.dataset.t === tab));
    document.querySelectorAll('.more-pane').forEach(p => p.hidden = p.dataset.t !== tab);
    if (tab === 'pray') renderPray();
    else if (tab === 'quran') { fillReciters(); renderSurahs(); qStatus(); loadReciters(); }
    else if (tab === 'trips') renderTrips();
    else if (tab === 'park') renderPark();
    else if (tab === 'dtc') renderDtc();
    else if (tab === 'plate') fillPlateForm();
  }
  $('moreTabs').addEventListener('click', e => { const b = e.target.closest('button[data-t]'); if (b) showTab(b.dataset.t); });
  $('btnMore').onclick = () => openMore();
  $('prayChip').onclick = () => openMore('pray');
  $('prayMethod').innerHTML = Object.entries(METHODS).map(([k, m]) => `<option value="${k}">${m.name}</option>`).join('');
  $('prayMethod').onchange = () => { S.prayMethod = $('prayMethod').value; save(); renderPray(); prayTick(); };
  $('prayOn').onchange = () => { S.prayOn = $('prayOn').checked; save(); prayTick(); };
  $('prayVoice').onchange = () => { S.prayVoice = $('prayVoice').checked; save(); };
  $('prayAdjBtn').onclick = () => {
    const a = S.prayAdj || {};
    const v = prompt('تعديل الأوقات بالدقائق إذا اختلفت عن مسجدكم (الفجر،الشروق،الظهر،العصر،المغرب،العشاء)\nمثال: 0,0,2,0,3,0', PRAYERS.map(p => a[p.id] || 0).join(','));
    if (v == null) return;
    const n = v.split(/[,،\s]+/).map(x => parseInt(x.replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d))) || 0);
    S.prayAdj = {}; PRAYERS.forEach((p, i) => { if (n[i]) S.prayAdj[p.id] = Math.max(-30, Math.min(30, n[i])); });
    save(); renderPray(); prayTick();
  };
  setInterval(() => { if ($('moreDlg').open && !$('qibla').closest('.more-pane').hidden) drawQibla(); }, 1000);

  // التشغيل
  renderPlate(); prayTick(); tripTick();
  setInterval(prayTick, 20000);
  setInterval(tripTick, 5000);
  window.__feat = { prayTimes, nextPrayer, qiblaBearing, endTrip, get CUR() { return CUR; }, get TRIPS() { return TRIPS; }, get PARK() { return PARK; } };


  /* ---------- شاشة الأذكار عند السكون ----------
     بعد S.zikrIdle دقيقة بلا لمس تظهر الأذكار، تتغير كل دقيقة مع رنّة خفيفة، وتختفي عند لمس الشاشة.
     أزرار المقود لا تغلقها (عدّاد الاستغفار يبقى يعمل ويظهر فيها). */
  const ADHKAR = [
    'سُبْحَانَ اللهِ وَبِحَمْدِهِ، سُبْحَانَ اللهِ الْعَظِيمِ',
    'لَا إِلَهَ إِلَّا اللهُ وَحْدَهُ لَا شَرِيكَ لَهُ، لَهُ الْمُلْكُ وَلَهُ الْحَمْدُ، وَهُوَ عَلَى كُلِّ شَيْءٍ قَدِيرٌ',
    'أَسْتَغْفِرُ اللهَ وَأَتُوبُ إِلَيْهِ',
    'لَا حَوْلَ وَلَا قُوَّةَ إِلَّا بِاللهِ',
    'سُبْحَانَ اللهِ، وَالْحَمْدُ لِلَّهِ، وَلَا إِلَهَ إِلَّا اللهُ، وَاللهُ أَكْبَرُ',
    'اللَّهُمَّ صَلِّ وَسَلِّمْ عَلَى نَبِيِّنَا مُحَمَّدٍ',
    'حَسْبِيَ اللهُ لَا إِلَهَ إِلَّا هُوَ، عَلَيْهِ تَوَكَّلْتُ، وَهُوَ رَبُّ الْعَرْشِ الْعَظِيمِ',
    'سُبْحَانَ اللهِ وَبِحَمْدِهِ، عَدَدَ خَلْقِهِ، وَرِضَا نَفْسِهِ، وَزِنَةَ عَرْشِهِ، وَمِدَادَ كَلِمَاتِهِ',
    'لَا إِلَهَ إِلَّا أَنْتَ سُبْحَانَكَ إِنِّي كُنْتُ مِنَ الظَّالِمِينَ',
    'رَبَّنَا آتِنَا فِي الدُّنْيَا حَسَنَةً وَفِي الْآخِرَةِ حَسَنَةً وَقِنَا عَذَابَ النَّارِ',
    'اللَّهُمَّ إِنِّي أَسْأَلُكَ الْعَفْوَ وَالْعَافِيَةَ فِي الدُّنْيَا وَالْآخِرَةِ',
    'يَا حَيُّ يَا قَيُّومُ بِرَحْمَتِكَ أَسْتَغِيثُ، أَصْلِحْ لِي شَأْنِي كُلَّهُ، وَلَا تَكِلْنِي إِلَى نَفْسِي طَرْفَةَ عَيْنٍ',
    'بِسْمِ اللهِ الَّذِي لَا يَضُرُّ مَعَ اسْمِهِ شَيْءٌ فِي الْأَرْضِ وَلَا فِي السَّمَاءِ، وَهُوَ السَّمِيعُ الْعَلِيمُ',
    'رَضِيتُ بِاللهِ رَبًّا، وَبِالْإِسْلَامِ دِينًا، وَبِمُحَمَّدٍ ﷺ نَبِيًّا',
    'اللَّهُمَّ أَعِنِّي عَلَى ذِكْرِكَ وَشُكْرِكَ وَحُسْنِ عِبَادَتِكَ',
    'سُبْحَانَ الَّذِي سَخَّرَ لَنَا هَذَا وَمَا كُنَّا لَهُ مُقْرِنِينَ، وَإِنَّا إِلَى رَبِّنَا لَمُنْقَلِبُونَ',
    'اللَّهُمَّ إِنِّي أَعُوذُ بِكَ مِنَ الْهَمِّ وَالْحَزَنِ، وَالْعَجْزِ وَالْكَسَلِ، وَالْبُخْلِ وَالْجُبْنِ، وَضَلَعِ الدَّيْنِ وَغَلَبَةِ الرِّجَالِ',
    'رَبِّ اغْفِرْ لِي وَتُبْ عَلَيَّ، إِنَّكَ أَنْتَ التَّوَّابُ الرَّحِيمُ',
    'أَعُوذُ بِكَلِمَاتِ اللهِ التَّامَّاتِ مِنْ شَرِّ مَا خَلَقَ',
    'يَا مُقَلِّبَ الْقُلُوبِ، ثَبِّتْ قَلْبِي عَلَى دِينِكَ',
    'اللَّهُمَّ إِنَّكَ عَفُوٌّ تُحِبُّ الْعَفْوَ فَاعْفُ عَنِّي',
    'أَلَا بِذِكْرِ اللهِ تَطْمَئِنُّ الْقُلُوبُ',
    'رَبَّنَا لَا تُزِغْ قُلُوبَنَا بَعْدَ إِذْ هَدَيْتَنَا، وَهَبْ لَنَا مِنْ لَدُنْكَ رَحْمَةً، إِنَّكَ أَنْتَ الْوَهَّابُ',
    'الْحَمْدُ لِلَّهِ الَّذِي بِنِعْمَتِهِ تَتِمُّ الصَّالِحَاتُ',
    'اللَّهُمَّ اهْدِنِي وَسَدِّدْنِي',
    'رَبِّ زِدْنِي عِلْمًا',
    'اللَّهُمَّ أَنْتَ رَبِّي لَا إِلَهَ إِلَّا أَنْتَ، خَلَقْتَنِي وَأَنَا عَبْدُكَ، وَأَنَا عَلَى عَهْدِكَ وَوَعْدِكَ مَا اسْتَطَعْتُ، أَعُوذُ بِكَ مِنْ شَرِّ مَا صَنَعْتُ، أَبُوءُ لَكَ بِنِعْمَتِكَ عَلَيَّ، وَأَبُوءُ بِذَنْبِي فَاغْفِرْ لِي، فَإِنَّهُ لَا يَغْفِرُ الذُّنُوبَ إِلَّا أَنْتَ',
    'سُبْحَانَ اللهِ وَبِحَمْدِهِ، أَسْتَغْفِرُ اللهَ وَأَتُوبُ إِلَيْهِ',
  ];
  // دعاء استيداع الأبناء — يُعرض أجزاؤه متتالية (جزء كل دقيقة)
  const DUA_ABNAA = [
    'اللَّهُمَّ إِنِّي اسْتَوْدَعْتُكَ أَبْنَائِي يَا مَنْ لَا تَضِيعُ وَدَائِعُهُ، فَثَبِّتْهُمْ عَلَى طَاعَتِكَ. اللَّهُمَّ إِنِّي اسْتَوْدَعْتُكَ إِيمَانَهُمْ، فَلَا تُزِغْ قُلُوبَهُمْ بَعْدَ إِذْ هَدَيْتَهُمْ',
    'اللَّهُمَّ إِنِّي اسْتَوْدَعْتُكَ صِحَّتَهُمْ وَعَافِيَتَهُمْ، فَأَلْبِسْهُمْ لِبَاسَ الصِّحَّةِ وَالْعَافِيَةِ. اللَّهُمَّ إِنِّي اسْتَوْدَعْتُكَ أَعْيُنَهُمْ وَأَسْمَاعَهُمْ وَأَلْسِنَتَهُمْ وَقُلُوبَهُمْ وَجَوَارِحَهُمْ، فَاحْفَظْهَا بِحِفْظِكَ',
    'اللَّهُمَّ إِنِّي اسْتَوْدَعْتُكَ أَخْلَاقَهُمْ فَجَمِّلْهَا. اللَّهُمَّ إِنِّي اسْتَوْدَعْتُكَ مُسْتَقْبَلَهُمْ وَدِرَاسَتَهُمْ، فَوَفِّقْهُمْ حَيْثُ كَانُوا. اللَّهُمَّ اكْتُبْ لَهُمُ الْخَيْرَ، وَافْتَحْ لَهُمْ أَبْوَابَ الْخَيْرِ وَالْبَرَكَةِ وَالتَّوْفِيقِ يَا رَبَّ الْعَالَمِينَ',
    'اللَّهُمَّ احْفَظْهُمْ مِنْ كُلِّ عَيْنٍ حَاسِدَةٍ، وَمِنْ كُلِّ نَفْسٍ حَاقِدَةٍ، وَمِنْ كُلِّ ذِي شَرٍّ يَا رَبَّ الْعَالَمِينَ. اللَّهُمَّ اجْعَلْهُمْ مِنْ عِبَادِكَ الصَّالِحِينَ، اللَّهُمَّ ارْزُقْنِي بِرَّهُمْ. اللَّهُمَّ إِنَّهُمْ قِطْعَةٌ مِنْ قَلْبِي، وَلَا حَوْلَ وَلَا قُوَّةَ لَنَا إِلَّا بِكَ',
  ].map((t, i, a) => ({ t, h: `دعاء استيداع الأبناء (${fmtNum(i + 1)}/${fmtNum(a.length)})`, next: i < a.length - 1 }));
  ADHKAR.push(...DUA_ABNAA);
  const ADHKAR_AM = ['أَصْبَحْنَا وَأَصْبَحَ الْمُلْكُ لِلَّهِ، وَالْحَمْدُ لِلَّهِ، لَا إِلَهَ إِلَّا اللهُ وَحْدَهُ لَا شَرِيكَ لَهُ',
    'اللَّهُمَّ بِكَ أَصْبَحْنَا، وَبِكَ أَمْسَيْنَا، وَبِكَ نَحْيَا، وَبِكَ نَمُوتُ، وَإِلَيْكَ النُّشُورُ'];
  const ADHKAR_PM = ['أَمْسَيْنَا وَأَمْسَى الْمُلْكُ لِلَّهِ، وَالْحَمْدُ لِلَّهِ، لَا إِلَهَ إِلَّا اللهُ وَحْدَهُ لَا شَرِيكَ لَهُ',
    'اللَّهُمَّ بِكَ أَمْسَيْنَا، وَبِكَ أَصْبَحْنَا، وَبِكَ نَحْيَا، وَبِكَ نَمُوتُ، وَإِلَيْكَ الْمَصِيرُ'];
  let zkLastTouch = Date.now(), zkOn = false, zkNext = 0, zkI = Math.floor(Math.random() * ADHKAR.length), zkTimeout = null;
  const zkTouch = () => { zkLastTouch = Date.now(); if (zkOn) zikrHide(); };
  ['pointerdown', 'keydown', 'wheel'].forEach(ev => document.addEventListener(ev, zkTouch, { capture: true, passive: true }));
  function zikrPool() {
    const h = new Date().getHours();
    return ADHKAR.concat(h >= 4 && h < 11 ? ADHKAR_AM : h >= 15 && h < 21 ? ADHKAR_PM : []);
  }
  function zikrShow(first) {
    const pool = zikrPool();
    const cur = pool[zkI];
    if (!first && cur && cur.next) zkI = (zkI + 1) % pool.length;          // دعاء طويل: الجزء التالي مباشرة
    else { zkI = (zkI + 1 + (first ? 0 : Math.floor(Math.random() * 3))) % pool.length;
      while (pool[zkI].h && !/\(1\/|\(١\//.test(pool[zkI].h)) zkI = (zkI + 1) % pool.length; }  // ابدأ الدعاء من أوله
    const it = pool[zkI], t = typeof it === 'string' ? it : it.t, el = $('zkText');
    $('zkHead').textContent = it.h || ''; $('zkHead').hidden = !it.h;
    el.classList.remove('in'); void el.offsetWidth;
    el.textContent = t; el.classList.toggle('long', t.length > 110); el.classList.toggle('xlong', t.length > 200); el.classList.add('in');
    // إزاحة بسيطة كل مرة لحماية الشاشة من ثبات الصورة
    $('zkBox').style.transform = `translate(${Math.round(Math.random() * 40 - 20)}px, ${Math.round(Math.random() * 30 - 15)}px)`;
    if (!first && S.zikrSound) playClip('zikr_chime');
  }
  function zikrClock() {
    const d = new Date(), nu = S.digits === 'latn' ? 'latn' : 'arab';
    $('zkClock').textContent = d.toLocaleTimeString('ar-u-nu-' + nu, { hour: 'numeric', minute: '2-digit' });
    let ds = d.toLocaleDateString('ar', { weekday: 'long' });
    try { ds += ' • ' + d.toLocaleDateString('ar-SA-u-ca-islamic-umalqura-nu-' + nu, { day: 'numeric', month: 'long' }); } catch (e) {}
    $('zkDate').textContent = ds;
    const sp = live.speed != null ? Math.round(live.speed) : null;
    $('zkSpeed').hidden = !(sp > 3); if (sp > 3) $('zkSpeed').textContent = sp + ' كم/س';
    const pb = $('pbNum'); $('zkCount').textContent = pb && +P.n ? 'الاستغفار: ' + (+P.n).toLocaleString('ar-u-nu-' + nu) : '';
  }
  function zikrStart(preview) {
    zkOn = true; $('zikrSaver').hidden = false;
    zikrShow(true); zikrClock(); zkNext = Date.now() + 60000;
    if (preview) zkLastTouch = Date.now();
  }
  function zikrHide() { zkOn = false; $('zikrSaver').hidden = true; }
  // مهلة السكون: من إعداد سكون الشاشة في أندرويد (اللانشر يمنع إطفاء الشاشة ويعرض الأذكار بدلاً منه)
  let sysTimeout = -1;
  function readSysTimeout() { try { if (NATIVE && Android.screenTimeout) sysTimeout = +Android.screenTimeout(); } catch (e) {} }
  readSysTimeout(); setInterval(readSysTimeout, 30000);
  function zikrIdleMs() {
    if (S.zikrIdle !== 'sys') return (+S.zikrIdle || 2) * 60000;
    if (sysTimeout > 0) return sysTimeout;
    return sysTimeout === 0 ? Infinity : 2 * 60000;   // «أبداً» في الجهاز = لا تظهر، وغير معروفة = دقيقتان
  }
  function zikrSysNote() {
    const el = $('zikrSysNote'); if (!el) return;
    readSysTimeout();
    const f = ms => { if (ms < 60000) return Math.round(ms / 1000) + ' ثانية'; const m = +(ms / 60000).toFixed(1);
      return m === 1 ? 'دقيقة' : m === 2 ? 'دقيقتان' : m > 2 && m <= 10 && m % 1 === 0 ? m + ' دقائق' : m + ' دقيقة'; };
    el.textContent = !NATIVE ? '' : sysTimeout > 0 ? 'سكون الشاشة في الجهاز: ' + f(sysTimeout)
      : sysTimeout === 0 ? 'سكون الشاشة في الجهاز: أبداً — لن تظهر الأذكار حتى تغيّره' : 'تعذّرت قراءة إعداد السكون — تُستخدم دقيقتان';
  }
  $('btnDisplaySet').onclick = () => { try { Android.openDisplaySettings(); } catch (e) {} };
  $('sZikrIdle').addEventListener('change', zikrSysNote);
  $('btnSettings').addEventListener('click', () => setTimeout(zikrSysNote, 50));
  function anyDialogOpen() { return [...document.querySelectorAll('dialog')].some(d => d.open); }
  setInterval(() => {
    if (zkOn) {
      if (S.zikrStop && (live.speed || 0) > 8) { zikrHide(); zkLastTouch = Date.now(); return; }
      zikrClock();
      if (Date.now() >= zkNext) { zikrShow(false); zkNext = Date.now() + 60000; }
      return;
    }
    if (!S.zikr || document.visibilityState !== 'visible' || anyDialogOpen() || nav) return;
    if (S.zikrStop && (live.speed || 0) > 8) return;
    if (Date.now() - zkLastTouch >= zikrIdleMs()) zikrStart();
  }, 1000);
  $('zikrPreview').onclick = () => { $('settings').close(); setTimeout(() => zikrStart(true), 300); };
  window.__zikr = { start: zikrStart, show: zikrShow, hide: zikrHide, get on() { return zkOn; } };


  /* ---------- المساعد الصوتي ----------
     زر 🎤 أو زر المقود → يسمع جملة واحدة (خدمة التعرّف على الكلام في الجهاز) → يفهم الأمر وينفّذه ويرد بالصوت. */
  const AR = t => String(t || '').toLowerCase().replace(/[\u064B-\u065F\u0670\u0640]/g, '').replace(/[أإآٱ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي').replace(/ؤ/g, 'و').replace(/ئ/g, 'ي').replace(/[^\u0600-\u06FFa-z0-9 ]/g, ' ').replace(/\s+/g, ' ').trim();
  // أسماء شائعة تُنطق بالعربي ← كلمات تُبحث في اسم التطبيق أو حزمته
  const APP_ALIAS = [
    [/تيوب ?م[اي]?ت|توب ?ميت|تيوبمات/, ['tubemate']],
    [/يوتيوب ميوزك|يوتيوب موسيقي/, ['youtube.music', 'youtube music']],
    [/يوتيوب|يوتوب/, ['com.google.android.youtube', 'youtube']],
    [/سبوتيفاي|سبوتفاي|سبوتي فاي/, ['spotify']],
    [/انغامي|أنغامي/, ['anghami']],
    [/واتساب|واتس اب|الواتس/, ['whatsapp']],
    [/(خرايط|الخرايط|خريطه)( (جوجل|قوقل|غوغل))?|قوقل ماب|جوجل ماب/, ['com.google.android.apps.maps', 'maps']],
    [/فيس ?بوك/, ['com.facebook.katana', 'facebook']], [/انستقرام|انستغرام|انستا/, ['instagram']],
    [/ويز|وايز/, ['waze']],
    [/الاعدادات|الضبط/, ['com.android.settings']],
    [/المتصفح|كروم/, ['chrome', 'browser']],
    [/الراديو|راديو/, ['radio', 'fm']],
    [/البلوتوث|الهاتف|المكالمات/, ['bt', 'bluetooth', 'phone', 'dialer']],
    [/الكاميرا/, ['camera']],
    [/نتفليكس/, ['netflix']], [/تيك ?توك/, ['tiktok', 'musically']], [/سناب/, ['snapchat']], [/شاهد/, ['shahid']],
  ];
  function findApp(q) {
    const list = NATIVE ? getInstalled() : S.apps.map(a => ({ pkg: a.target, name: a.name }));
    const nq = AR(q).replace(/^(تطبيق|برنامج) /, '');
    if (!nq) return null;
    for (const [re, keys] of APP_ALIAS) if (re.test(nq)) {
      for (const k of keys) { const m = list.find(x => x.pkg === k) || list.find(x => (x.pkg + ' ' + x.name).toLowerCase().includes(k)); if (m) return m; }
    }
    return list.find(x => AR(x.name) === nq) || list.find(x => AR(x.name).includes(nq) || (nq.length > 3 && nq.includes(AR(x.name)) && AR(x.name).length > 2)) || null;
  }
  function findSurah(q) {
    const nq = AR(q).replace(/^سوره /, '').replace(/^ال/, '');
    if (!nq) return 0;
    let i = SURAHS.findIndex(n => AR(n).replace(/^ال/, '') === nq);
    if (i < 0) i = SURAHS.findIndex(n => AR(n).replace(/^ال/, '').startsWith(nq) && nq.length > 1);
    return i + 1;
  }
  function vaSpeak(t) {
    $('vaReply').textContent = t;
    try { if (NATIVE && Android.speak) Android.speak(t); else { const u = new SpeechSynthesisUtterance(t); u.lang = 'ar-SA'; speechSynthesis.speak(u); } } catch (e) {}
  }
  const nf = n => fmtNum(n);
  const VERB = '(?:شغل|شغلي|شغللي|افتح|افتحي|افتح لي|شغل لي|ابي|ابغي|ابغا|اريد|ودي|حط|دخلني|روح)';
  async function vaHandle(raw, alts) {
    const cands = [raw, ...(alts || [])].map(AR).filter(Boolean);
    const t = cands[0] || '';
    const any = re => cands.some(c => re.test(c));
    const pick = re => { for (const c of cands) { const m = c.match(re); if (m) return m; } return null; };
    let m;
    // الملاحة
    if (any(/(وقف|الغ|اوقف|انه).{0,6}(الملاحه|التوجيه|الرحله)/)) { if (nav) { stopNav(); return vaSpeak('أوقفت الملاحة'); } return vaSpeak('ما فيه ملاحة شغّالة'); }
    if (any(/(البيت|المنزل)/) && any(/(ودني|وديني|خذني|روحني|رجعني|الطريق|ارجع|روح|ملاحه|وصلني)/)) {
      if (!S.home) return vaSpeak('ما حفظت موقع البيت. اضغط زر البيت في الخريطة أول مرة');
      startNav({ lat: S.home.lat, lon: S.home.lon, name: 'المنزل' }); return vaSpeak('أبشر، الطريق للبيت');
    }
    if ((m = pick(/^(?:ودني|وديني|خذني|روحني|وصلني|ابي اروح|ابغي اروح|ابغا اروح|اريد اروح|توجه|الطريق|ملاحه)(?: (?:الي|علي|لين|حق|ل))? (.+)$/))) {
      const q = m[1].replace(/^(الي|علي) /, '');
      $('navQ').value = q; vaSpeak('أدوّر على ' + q);
      await search(q);
      const first = $('navResults').querySelector('button');
      if (first && first.querySelector('b')) { const nm = first.querySelector('b').textContent; first.click(); return vaSpeak('أبشر، الطريق إلى ' + nm); }
      return vaSpeak('ما لقيت ' + q);
    }
    // الصلاة
    if (any(/(الصلاه|الاذان|اذان|صلاه)/) && !any(/سوره/)) {
      const n = nextPrayer(); if (!n) return vaSpeak('ما قدرت أحسب أوقات الصلاة. شغّل الـ GPS');
      const mins = Math.round((n.at - Date.now()) / 60000), h = Math.floor(mins / 60), mm = mins % 60;
      const left = (h ? (h === 1 ? 'ساعة' : h === 2 ? 'ساعتين' : nf(h) + ' ساعات') + (mm ? ' و' : '') : '') + (mm ? (mm === 1 ? 'دقيقة' : mm === 2 ? 'دقيقتين' : nf(mm) + ' دقيقة') : '');
      return vaSpeak(`باقي على صلاة ${n.name} ${left || 'أقل من دقيقة'}، الساعة ${n.at.toLocaleTimeString('ar-u-nu-' + (S.digits === 'latn' ? 'latn' : 'arab'), { hour: 'numeric', minute: '2-digit' })}`);
    }
    // القرآن
    if (any(/(وقف|اوقف|سكر|طفي).{0,4}(القران|التلاوه)/)) { qCmd('stop'); return vaSpeak('أوقفت القرآن'); }
    if ((m = pick(/سوره (.+)$/))) {
      const n = findSurah(m[1]); if (!n) return vaSpeak('ما عرفت السورة ' + m[1]);
      qPlay(n, false); return vaSpeak('سورة ' + SURAHS[n - 1]);
    }
    if (any(/(شغل|افتح|ابي|ابغي|اريد).{0,6}(القران|قران)/)) { qPlay(1, true); return vaSpeak('أبشر، القرآن الكريم'); }
    // الاستغفار والأذكار
    if (any(/(صفر|صفري|امسح).{0,6}(العداد|الاستغفار)/)) { P = { n: 0, by: {} }; savePresses(); renderPresses(); return vaSpeak('صفّرت عدّاد الاستغفار'); }
    if (any(/(كم|عدد).{0,6}(الاستغفار|استغفرت|العداد)/)) return vaSpeak('عدّاد الاستغفار ' + nf(P.n));
    if (any(/^(الاذكار|اذكار|شاشه الاذكار)$/)) { vaClose(); setTimeout(() => zikrStart(true), 400); return; }
    // الوقت والتاريخ
    if (any(/(كم الساعه|الساعه كم|كم الوقت|الوقت الحين)/)) return vaSpeak('الساعة ' + new Date().toLocaleTimeString('ar-u-nu-' + (S.digits === 'latn' ? 'latn' : 'arab'), { hour: 'numeric', minute: '2-digit' }));
    if (any(/(التاريخ|اليوم كم|كم اليوم|وش اليوم|ايش اليوم)/)) {
      const d = new Date(); let h = ''; try { h = '، ' + d.toLocaleDateString('ar-SA-u-ca-islamic-umalqura', { day: 'numeric', month: 'long' }); } catch (e) {}
      return vaSpeak(d.toLocaleDateString('ar', { weekday: 'long', day: 'numeric', month: 'long' }) + h);
    }
    // الوقود والمسافة
    if (any(/(البنزين|الوقود|المسافه المتبقيه|كم باقي|كم يمشي|كم تمشي)/)) { const r = $('range').textContent; return vaSpeak(/\d|[٠-٩]/.test(r) ? 'المسافة المتبقية تقريباً ' + r + ' كيلو' : 'ما عندي قراءة للوقود الحين'); }
    // الوسائط والصوت
    if (any(/^(التالي|الي بعده|اللي بعده|الاغنيه الجايه|بعده|قدم)$/)) { NATIVE && Android.mediaKey('next'); return vaSpeak('التالي'); }
    if (any(/^(السابق|الي قبله|اللي قبله|رجع)$/)) { NATIVE && Android.mediaKey('prev'); return vaSpeak('السابق'); }
    if (any(/^(وقف|اوقف|ايقاف|سكت|اسكت|بوز|وقف الاغنيه|وقف الصوت)$/)) { NATIVE && Android.mediaKey('pause'); return vaClose(); }
    if (any(/^(كمل|استمر|كملي|شغل)$/)) { NATIVE && Android.mediaKey('play'); return vaClose(); }
    if (any(/(ارفع|علي|زود).{0,4}(الصوت)/)) { if (NATIVE) for (let i = 0; i < 3; i++) Android.volume(1); return vaClose(); }
    if (any(/(نزل|خفض|وطي|قلل).{0,4}(الصوت)/)) { if (NATIVE) for (let i = 0; i < 3; i++) Android.volume(-1); return vaClose(); }
    // فتح تطبيق
    m = pick(new RegExp('^' + VERB + '(?: (?:لي|لنا))? (.+)$'));
    const q = m ? m[1] : t;
    const app = findApp(q) || (m ? null : null);
    if (app) { vaSpeak('أبشر، ' + app.name); setTimeout(() => { vaClose(); launch(app.pkg); }, 900); return; }
    if (m) return vaSpeak('ما لقيت تطبيق اسمه ' + m[1]);
    vaSpeak('ما فهمت «' + raw + '»');
  }
  let vaPoll = null, vaSeq = -1, vaBusy = false;
  function vaOpen() {
    $('vaBox').hidden = false; $('vaText').textContent = ''; $('vaReply').textContent = ''; $('vaState').textContent = 'أسمعك… تكلّم';
    $('vaBox').classList.add('listening'); vaBusy = true;
    if (!NATIVE || !Android.voiceListen) {
      const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
      if (!SR) { $('vaState').textContent = 'المساعد متاح على شاشة السيارة'; return; }
      const r = new SR(); r.lang = 'ar-SA'; r.maxAlternatives = 5; r.interimResults = true;
      r.onresult = e => { const res = e.results[e.results.length - 1]; $('vaText').textContent = res[0].transcript;
        if (res.isFinal) { vaDone(res[0].transcript, [...res].map(x => x.transcript)); } };
      r.onerror = () => vaFail(); r.start(); return;
    }
    Android.voiceListen('ar-SA');
    clearInterval(vaPoll); vaSeq = -1;
    vaPoll = setInterval(() => {
      let st; try { st = JSON.parse(Android.voiceStatus()); } catch (e) { return; }
      if (st.seq === vaSeq && st.s !== 'speaking') return; vaSeq = st.seq;
      $('vaMic').style.transform = `scale(${1 + Math.max(0, Math.min(10, st.rms || 0)) / 70})`;
      if (st.s === 'perm') $('vaState').textContent = 'اسمح للانشر باستخدام المايك';
      else if (st.s === 'listening') $('vaState').textContent = 'أسمعك… تكلّم';
      else if (st.s === 'speaking') { $('vaState').textContent = 'أسمعك…'; if (st.partial) $('vaText').textContent = st.partial; }
      else if (st.s === 'thinking') $('vaState').textContent = 'لحظة…';
      else if (st.s === 'done') { clearInterval(vaPoll); vaDone(st.text, st.alts); }
      else if (st.s === 'error') { clearInterval(vaPoll); vaFail(st.err); }
    }, 120);
  }
  window.onMicPerm = ok => { if (ok && !$('vaBox').hidden) vaOpen(); else if (!ok) $('vaState').textContent = 'لازم تسمح بالمايك عشان يشتغل المساعد'; };
  function vaDone(text, alts) {
    $('vaBox').classList.remove('listening'); vaBusy = false;
    $('vaText').textContent = text ? '«' + text + '»' : '';
    $('vaState').textContent = '';
    if (!text) return vaFail(7);
    vaHandle(text, alts).catch(e => vaSpeak('صار خطأ')).finally(() => { clearTimeout(vaAuto); vaAuto = setTimeout(vaClose, 6000); });
  }
  let vaAuto = null;
  function vaFail(code) {
    $('vaBox').classList.remove('listening'); vaBusy = false;
    const msg = { 1: 'ما فيه إنترنت لخدمة الكلام', 2: 'ما فيه إنترنت لخدمة الكلام', 3: 'المايك مشغول (يمكن البلوتوث أو برنامج ثاني)', 6: 'ما سمعت شي', 7: 'ما فهمت، جرّب مرة ثانية', 8: 'الخدمة مشغولة، جرّب بعد شوي', 9: 'لازم تسمح بالمايك', '-1': 'خدمة التعرّف على الكلام غير موجودة في الجهاز (ثبّت تطبيق Google)' };
    $('vaState').textContent = msg[code] || 'ما سمعت شي';
    clearTimeout(vaAuto); vaAuto = setTimeout(vaClose, 4000);
  }
  function vaClose() { clearInterval(vaPoll); clearTimeout(vaAuto); if (vaBusy && NATIVE && Android.voiceStop) Android.voiceStop(); vaBusy = false; $('vaBox').hidden = true; }
  function googleAssist() {
    if (zkOn) zikrHide();
    if (NATIVE && Android.googleAssistant && Android.googleAssistant()) return true;
    toast('مساعد جوجل غير متاح في الشاشة — يُستخدم المساعد المدمج'); vaOpen(); return false;
  }
  function vaToggle() { if (!$('vaBox').hidden && vaBusy) return vaClose(); if (zkOn) zikrHide(); if (S.vaMode === 'google') return googleAssist(); vaOpen(); }
  // ضغطة: المساعد المختار • ضغط مطوّل: الآخر
  { let t = null, long = false; const b = $('btnMic');
    b.addEventListener('pointerdown', () => { long = false; t = setTimeout(() => { long = true; if (S.vaMode === 'google') vaOpen(); else googleAssist(); }, 700); });
    b.addEventListener('pointerup', () => clearTimeout(t)); b.addEventListener('pointerleave', () => clearTimeout(t));
    b.addEventListener('contextmenu', e => e.preventDefault());
    b.onclick = () => { if (!long) vaToggle(); }; }
  $('vaClose').onclick = vaClose;
  $('vaBox').addEventListener('click', e => { if (e.target === $('vaBox')) vaClose(); });
  window.__va = { handle: vaHandle, findApp, findSurah, AR };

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
