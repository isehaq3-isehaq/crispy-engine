/* قراءة OBD-II عبر قطعة ELM327 بلوتوث منخفض الطاقة (Web Bluetooth) */
const OBD = (() => {
  const SERVICES = [0xfff0, 0xffe0, 0x18f0, 'e7810a71-73ae-499d-8c15-faa9aef0c3f2'];
  let device, writeCh, notifyCh, buf = '', pending = null, polling = false, onData = () => {}, onLog = () => {}, onState = () => {};
  const enc = new TextEncoder(), dec = new TextDecoder();
  const supported = () => 'bluetooth' in navigator;

  function handle(e) {
    buf += dec.decode(e.target.value);
    if (buf.includes('>')) {
      const res = buf.replace(/>/g, '').trim(); buf = '';
      if (pending) { const p = pending; pending = null; p(res); }
    }
  }

  function send(cmd, timeout = 2500) {
    return new Promise(async (resolve) => {
      const t = setTimeout(() => { pending = null; resolve(''); }, timeout);
      pending = (r) => { clearTimeout(t); resolve(r); };
      try {
        const data = enc.encode(cmd + '\r');
        if (writeCh.properties.writeWithoutResponse) await writeCh.writeValueWithoutResponse(data);
        else await writeCh.writeValue(data);
      } catch (err) { clearTimeout(t); pending = null; resolve(''); }
    });
  }

  // يستخرج بايتات الاستجابة لأمر PID مثل "410D3C"
  function parse(res, pid) {
    const hex = res.replace(/[^0-9A-F]/gi, '').toUpperCase();
    const key = '41' + pid;
    const i = hex.indexOf(key);
    if (i < 0) return null;
    const bytes = [];
    for (let j = i + 4; j + 2 <= hex.length && bytes.length < 4; j += 2) bytes.push(parseInt(hex.substr(j, 2), 16));
    return bytes;
  }

  const PIDS = {
    '0D': b => ({ speed: b[0] }),
    '2F': b => ({ fuel: b[0] * 100 / 255 }),
    '0C': b => ({ rpm: ((b[0] << 8) + b[1]) / 4 }),
    '05': b => ({ coolant: b[0] - 40 }),
  };
  const unsupported = new Set();

  async function poll() {
    let n = 0;
    while (polling) {
      // السرعة و RPM كل دورة، الوقود والحرارة كل 10 دورات
      const list = ['0D', '0C'];
      if (n % 10 === 0) list.push('2F', '05');
      for (const pid of list) {
        if (!polling || unsupported.has(pid)) continue;
        const res = await send('01' + pid);
        const b = parse(res, pid);
        if (b && b.length) onData(PIDS[pid](b));
        else if (/NO DATA|\?|ERROR/i.test(res)) { unsupported.add(pid); onLog(`PID ${pid}: غير مدعوم`); if (pid === '2F') onData({ fuelUnsupported: true }); }
      }
      n++;
      await new Promise(r => setTimeout(r, 300));
    }
  }

  async function connect() {
    if (!supported()) throw new Error('المتصفح لا يدعم Web Bluetooth. استخدم Chrome على أندرويد.');
    onState('wait');
    device = await navigator.bluetooth.requestDevice({ acceptAllDevices: true, optionalServices: SERVICES });
    device.addEventListener('gattserverdisconnected', () => { polling = false; onState('off'); onLog('انقطع الاتصال'); });
    onLog('جاري الاتصال بـ ' + (device.name || 'جهاز'));
    const server = await device.gatt.connect();
    let found = false;
    for (const s of SERVICES) {
      try {
        const svc = await server.getPrimaryService(s);
        for (const ch of await svc.getCharacteristics()) {
          if ((ch.properties.notify || ch.properties.indicate) && !notifyCh) notifyCh = ch;
          if ((ch.properties.write || ch.properties.writeWithoutResponse) && !writeCh) writeCh = ch;
        }
        if (notifyCh && writeCh) { found = true; break; }
      } catch (e) { /* خدمة غير موجودة */ }
    }
    if (!found) throw new Error('لم يتم العثور على خدمة ELM327 في هذا الجهاز');
    await notifyCh.startNotifications();
    notifyCh.addEventListener('characteristicvaluechanged', handle);
    for (const c of ['ATZ', 'ATE0', 'ATL0', 'ATS0', 'ATH0', 'ATSP0']) {
      const r = await send(c, c === 'ATZ' ? 4000 : 2000);
      onLog(`${c} → ${r.replace(/\s+/g, ' ')}`);
    }
    const r = await send('0100', 6000);
    onLog('0100 → ' + r.replace(/\s+/g, ' '));
    onState('on');
    polling = true; unsupported.clear(); poll();
    localStorage.setItem('obdName', device.name || '');
  }

  function disconnect() {
    polling = false;
    try { device && device.gatt.connected && device.gatt.disconnect(); } catch (e) {}
    writeCh = notifyCh = null; onState('off');
  }

  return {
    supported, connect, disconnect,
    set onData(f) { onData = f; }, set onLog(f) { onLog = f; }, set onState(f) { onState = f; },
  };
})();
