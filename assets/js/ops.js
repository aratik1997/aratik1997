// Mission Control — everything interactive on the page.
(() => {
  const OPS = window.OPS || {};
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);

  // Show ⌘ on Macs, Ctrl elsewhere.
  if (isMac) $$('kbd[data-mod]').forEach((k) => { k.textContent = '⌘'; });

  // ---------- toast + copy ----------
  const toast = $('#toast');
  let toastTimer;
  const say = (msg) => {
    toast.textContent = msg;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 1800);
  };
  const copy = async (text, label) => {
    try {
      await navigator.clipboard.writeText(text);
    } catch {
      const t = document.createElement('textarea');
      t.value = text;
      document.body.appendChild(t);
      t.select();
      document.execCommand('copy');
      t.remove();
    }
    say(`copied ${label || text}`);
  };
  $$('[data-copy]').forEach((b) => b.addEventListener('click', () => copy(b.dataset.copy)));

  // ---------- boot sequence (once per visit) ----------
  const boot = () => {
    if (reduced || sessionStorage.getItem('booted')) return;
    sessionStorage.setItem('booted', '1');
    const c = OPS.counts || {};
    const lines = [
      `<span class="ok">$</span> ssh ${OPS.handle || 'dev'}@prod`,
      `mounting ${c.repos || 'all'} repositories … <span class="ok">ok</span>`,
      `health-checking ${c.sites || 0} live sites … <span class="ok">ok</span>`,
      `replaying ${c.stages || 0} pipeline stages … <span class="ok">ok</span>`,
      `bringing ${c.regions || 0} regions online … <span class="ok">ok</span>`,
      `<span class="ok">welcome.</span>`,
    ];
    const el = document.createElement('div');
    el.className = 'boot';
    el.innerHTML = '<div class="boot-log" aria-hidden="true"></div><p class="boot-skip">press any key to skip</p>';
    document.body.appendChild(el);
    const log = $('.boot-log', el);
    const bar = document.createElement('span');
    bar.className = 'bar';
    bar.innerHTML = '<span></span>';

    let i = 0;
    let timer;
    const finish = () => {
      clearTimeout(timer);
      el.classList.add('done');
      setTimeout(() => el.remove(), 500);
      window.removeEventListener('keydown', finish);
      el.removeEventListener('click', finish);
    };
    const step = () => {
      if (i < lines.length) {
        const p = document.createElement('div');
        p.innerHTML = lines[i];
        log.appendChild(p);
        if (!bar.isConnected) log.appendChild(bar);
        else log.appendChild(bar); // keep the bar last
        bar.firstChild.style.width = `${((i + 1) / lines.length) * 100}%`;
        i += 1;
        timer = setTimeout(step, i === 1 ? 260 : 190);
      } else {
        timer = setTimeout(finish, 320);
      }
    };
    window.addEventListener('keydown', finish);
    el.addEventListener('click', finish);
    step();
  };
  boot();

  // ---------- clock (Dhaka) ----------
  const clock = $('#clock');
  if (clock) {
    const fmt = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Dhaka', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
    const tick = () => { clock.textContent = fmt.format(new Date()); };
    tick();
    setInterval(tick, 1000);
  }

  // ---------- typed role ----------
  const typed = $('#typed');
  const phrases = (OPS.typed || []).filter(Boolean);
  if (typed && phrases.length > 1 && !reduced) {
    let p = 0;
    let n = phrases[0].length;
    let deleting = true;
    const loop = () => {
      const word = phrases[p];
      typed.textContent = word.slice(0, n);
      if (deleting) {
        n -= 1;
        if (n < 0) { deleting = false; p = (p + 1) % phrases.length; n = 0; }
        setTimeout(loop, 28);
      } else {
        n += 1;
        if (n > phrases[p].length) { deleting = true; n = phrases[p].length; setTimeout(loop, 2600); return; }
        setTimeout(loop, 55);
      }
    };
    setTimeout(loop, 3000);
  }

  // ---------- reveal on scroll + KPI count-up ----------
  const revealables = $$('.sec-head, .panel, .deploy, .kpis');
  revealables.forEach((el) => el.classList.add('reveal'));
  const countUp = (dd) => {
    const target = parseInt(dd.dataset.count, 10);
    if (!target || reduced) return;
    const suffix = dd.textContent.trim().endsWith('+') ? '+' : '';
    const start = performance.now();
    const frame = (t) => {
      const k = Math.min(1, (t - start) / 900);
      dd.textContent = Math.round(target * (1 - Math.pow(1 - k, 3))) + suffix;
      if (k < 1) requestAnimationFrame(frame);
    };
    requestAnimationFrame(frame);
  };
  const io = new IntersectionObserver((entries) => {
    entries.forEach((e) => {
      if (!e.isIntersecting) return;
      e.target.classList.add('in');
      if (e.target.classList.contains('kpis')) $$('dd[data-count]', e.target).forEach(countUp);
      io.unobserve(e.target);
    });
  }, { threshold: 0.12 });
  revealables.forEach((el) => io.observe(el));

  // ---------- scroll spy ----------
  const navLinks = $$('.topnav a[data-spy]');
  const spy = new IntersectionObserver((entries) => {
    entries.forEach((e) => {
      if (!e.isIntersecting) return;
      navLinks.forEach((a) => a.classList.toggle('is-on', a.dataset.spy === e.target.id));
    });
  }, { rootMargin: '-45% 0px -50% 0px' });
  navLinks.forEach((a) => { const s = document.getElementById(a.dataset.spy); if (s) spy.observe(s); });

  // ---------- live status board ----------
  const sparkline = (holder, points) => {
    const pts = points.filter((v) => v > 0);
    if (pts.length < 2) { holder.innerHTML = '<span class="dim mono">collecting…</span>'; return; }
    const w = 140; const h = 30;
    const max = Math.max(...pts) * 1.15; const min = Math.min(...pts) * 0.85;
    const xy = pts.map((v, i) => [(i / (pts.length - 1)) * w, h - ((v - min) / (max - min || 1)) * h]);
    const line = xy.map(([x, y]) => `${x.toFixed(1)},${y.toFixed(1)}`).join(' ');
    holder.innerHTML = `<svg viewBox="0 0 ${w} ${h}" preserveAspectRatio="none" aria-hidden="true">`
      + `<polygon class="area" points="0,${h} ${line} ${w},${h}"/><polyline points="${line}"/></svg>`;
    holder.title = `response time, last ${pts.length} checks: ${Math.min(...pts)}–${Math.max(...pts)} ms`;
  };
  $$('.status-row .trend').forEach((t) => sparkline(t, (t.dataset.points || '').split(',').map(Number)));

  const ageEl = $('#status-age');
  let checkedAt = parseInt(ageEl ? ageEl.dataset.ts : '0', 10) || 0;
  let skew = 0; // server clock minus ours, so "12s ago" is right whatever the visitor's clock says
  const showAge = () => {
    if (!ageEl || !checkedAt) return;
    const s = Math.max(0, Math.round(Date.now() / 1000 + skew - checkedAt));
    ageEl.textContent = s < 60 ? `${s}s ago` : `${Math.floor(s / 60)}m ago`;
  };
  setInterval(showAge, 1000);

  const applyStatus = (data) => {
    if (!data || !Array.isArray(data.sites)) return;
    if (data.now) skew = data.now - Date.now() / 1000;
    checkedAt = data.checked_at || checkedAt;
    let up = 0;
    data.sites.forEach((s) => {
      const row = $(`.status-row[data-site="${CSS.escape(s.name)}"]`);
      if (s.state === 'up') up += 1;
      if (!row) return;
      row.className = `status-row state-${s.state}`;
      $('[data-k="label"]', row).textContent = s.state;
      $('[data-k="code"]', row).textContent = s.code || '—';
      $('[data-k="ms"]', row).textContent = s.ms != null && s.code ? `${s.ms} ms` : '—';
      $('[data-k="uptime"]', row).textContent = s.uptime != null ? `${s.uptime}%` : '—';
      sparkline($('[data-k="trend"]', row), s.trend || []);
    });
    const sum = $('#status-summary');
    if (sum && data.sites.length) {
      const all = up === data.sites.length;
      sum.innerHTML = `<span class="pill ${all ? 'pill-ok' : 'pill-warn'}">${up}/${data.sites.length} operational</span>`;
    }
    showAge();
  };
  const poll = () => {
    if (document.hidden) return;
    fetch('status.php', { cache: 'no-store' }).then((r) => r.json()).then(applyStatus).catch(() => {});
  };
  if ($('#status-rows')) {
    poll();
    setInterval(poll, 30000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
  }

  // ---------- deployment filters ----------
  const tabs = $$('.tabs .tab');
  tabs.forEach((tab) => tab.addEventListener('click', () => {
    tabs.forEach((t) => { const on = t === tab; t.classList.toggle('is-on', on); t.setAttribute('aria-selected', on); });
    const f = tab.dataset.filter;
    $$('#deploys .deploy').forEach((d) => { d.hidden = f !== 'all' && d.dataset.cat !== f; });
  }));

  // ---------- career pipeline ----------
  const stages = $$('.stage');
  const playLog = (log) => {
    log.classList.remove('play');
    $$('.log-line', log).forEach((l, i) => { l.style.animationDelay = `${i * 0.09}s`; });
    void log.offsetWidth; // restart the animation
    log.classList.add('play');
  };
  const pick = (btn, focus) => {
    stages.forEach((s) => {
      const on = s === btn;
      s.classList.toggle('is-on', on);
      s.setAttribute('aria-selected', on);
      s.tabIndex = on ? 0 : -1;
      const log = document.getElementById(s.getAttribute('aria-controls'));
      log.hidden = !on;
      if (on) playLog(log);
    });
    if (focus) btn.focus();
  };
  stages.forEach((s, i) => {
    s.tabIndex = s.classList.contains('is-on') ? 0 : -1;
    s.addEventListener('click', () => pick(s));
    s.addEventListener('keydown', (e) => {
      const d = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
      if (d) { e.preventDefault(); pick(stages[(i + d + stages.length) % stages.length], true); }
    });
  });
  const firstLog = $('.log:not([hidden])');
  if (firstLog) {
    const lio = new IntersectionObserver((en) => { if (en[0].isIntersecting) { playLog(firstLog); lio.disconnect(); } }, { threshold: 0.4 });
    lio.observe(firstLog);
  }

  // ---------- service map ----------
  const topo = $('.topo-map');
  if (topo) {
    const svg = $('svg', topo);
    if (reduced && svg.pauseAnimations) svg.pauseAnimations();
    const listItems = $$('.topo-list li');
    const light = (hub, leaf) => {
      topo.classList.add('focus');
      $$('.edge, .node, .topo-list li', document).forEach((el) => {
        const h = el.dataset.hub; const l = el.dataset.leaf;
        let lit;
        if (leaf != null) lit = l === leaf || (el.classList.contains('hub') && h === hub) || (el.matches('.edge') && h === hub && l === undefined);
        else lit = h === hub;
        el.classList.toggle('is-lit', !!lit);
      });
    };
    const clear = () => {
      topo.classList.remove('focus');
      $$('.is-lit').forEach((el) => el.classList.remove('is-lit'));
    };
    $$('.node.hub, .node.leaf', topo).concat(listItems).forEach((n) => {
      const on = () => light(n.dataset.hub, n.dataset.leaf);
      n.addEventListener('mouseenter', on);
      n.addEventListener('focus', on);
      n.addEventListener('mouseleave', clear);
      n.addEventListener('blur', clear);
    });
  }

  // ---------- regions map ----------
  const regionNames = (() => {
    try { return new Intl.DisplayNames(['en'], { type: 'region' }); } catch { return null; }
  })();
  $$('.country[data-code]').forEach((c) => {
    const name = regionNames ? regionNames.of(c.dataset.code) : null;
    if (name && name !== c.dataset.code) c.textContent = name;
  });

  // Capital-ish coordinates for the pins. A country missing here is still
  // highlighted on the map; it just has no pin.
  const PINS = {
    BD: [23.81, 90.41], IN: [28.61, 77.21], MY: [3.14, 101.69], SA: [24.71, 46.68], AE: [25.2, 55.27],
    SG: [1.35, 103.82], TH: [13.76, 100.5], NP: [27.72, 85.32], BT: [27.47, 89.64], LK: [6.93, 79.86],
    MV: [4.18, 73.51], PK: [33.68, 73.05], CN: [39.9, 116.4], JP: [35.68, 139.69], KR: [37.57, 126.98],
    ID: [-6.2, 106.85], VN: [21.03, 105.85], PH: [14.6, 120.98], MM: [16.87, 96.2], KH: [11.56, 104.93],
    HK: [22.32, 114.17], TR: [41.01, 28.98], QA: [25.29, 51.53], KW: [29.38, 47.99], OM: [23.59, 58.41],
    BH: [26.23, 50.59], JO: [31.95, 35.93], EG: [30.04, 31.24], GB: [51.51, -0.13], FR: [48.86, 2.35],
    DE: [52.52, 13.4], IT: [41.9, 12.5], ES: [40.42, -3.7], NL: [52.37, 4.9], CH: [46.95, 7.45],
    US: [40.71, -74.0], CA: [43.65, -79.38], AU: [-33.87, 151.21], NZ: [-36.85, 174.76], RU: [55.76, 37.62],
    ZA: [-26.2, 28.05], KE: [-1.29, 36.82], BR: [-23.55, -46.63], MX: [19.43, -99.13], IR: [35.69, 51.39],
    IQ: [33.31, 44.36], AF: [34.56, 69.21], UZ: [41.3, 69.24], KZ: [43.24, 76.89],
  };
  const drawMap = () => {
    const el = $('#region-map');
    if (!el || typeof jsVectorMap === 'undefined') return;
    const visited = OPS.visited || [];
    const markers = visited.filter((c) => PINS[c]).map((c, i) => ({
      name: regionNames ? (regionNames.of(c) || c) : c, coords: PINS[c], home: i === 0 && c === visited[0],
    }));
    const map = new jsVectorMap({
      selector: '#region-map',
      map: 'world',
      zoomButtons: false,
      zoomOnScroll: false,
      selectedRegions: visited,
      regionsSelectable: false,
      markersSelectable: false,
      markers,
      regionStyle: {
        initial: { fill: '#121B26', stroke: '#1F2B3A', strokeWidth: 0.5, fillOpacity: 1 },
        hover: { fill: '#1A2735', cursor: 'default' },
        selected: { fill: '#1E6B4F' },
      },
      markerStyle: {
        initial: { r: 4.5, fill: '#3DDC97', stroke: '#070B10', strokeWidth: 2 },
        hover: { fill: '#FFFFFF', cursor: 'default' },
      },
      onRegionTooltipShow(event, tooltip, code) {
        if (!visited.includes(code)) event.preventDefault();
      },
    });
    // Mark the home pin so it can be styled differently.
    const homeEl = el.querySelector('.jvm-marker');
    if (homeEl && markers[0] && markers[0].home) {
      homeEl.setAttribute('r', '6.5');
      homeEl.setAttribute('fill', '#FFB547');
    }
    let rt;
    const refit = () => { clearTimeout(rt); rt = setTimeout(() => map.updateSize(), 150); };
    window.addEventListener('resize', refit);
    if ('ResizeObserver' in window) new ResizeObserver(refit).observe(el);
  };
  drawMap();

  // ---------- command palette ----------
  const pal = $('#palette');
  const q = $('#palette-q');
  const list = $('#palette-list');
  let items = [];
  let active = 0;
  let lastFocus = null;

  const go = (id) => () => { const s = document.getElementById(id); if (s) s.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth' }); };
  const open = (url) => () => window.open(url, '_blank', 'noopener');

  const commands = () => {
    const cmds = [];
    $$('.topnav a[data-spy]').forEach((a) => cmds.push({ group: 'Go to', label: a.textContent.trim(), ic: '#', hint: `~/${a.dataset.spy}`, run: go(a.dataset.spy) }));
    cmds.push({ group: 'Go to', label: 'Off-duty (gaming)', ic: '#', hint: '~/off-duty', run: go('off-duty') });
    if (OPS.email) cmds.push({ group: 'Actions', label: 'Copy email address', ic: '⧉', hint: OPS.email, run: () => copy(OPS.email, 'email') });
    if (OPS.email) cmds.push({ group: 'Actions', label: 'Write an email', ic: '✉', hint: 'mailto', run: () => { location.href = `mailto:${OPS.email}`; } });
    cmds.push({ group: 'Actions', label: 'Download résumé (PDF)', ic: '↓', hint: 'resume.php', run: () => { location.href = 'resume.php'; } });
    if (OPS.phone) cmds.push({ group: 'Actions', label: 'Copy phone number', ic: '⧉', hint: OPS.phone, run: () => copy(OPS.phone, 'phone number') });
    (OPS.projects || []).forEach((p) => cmds.push({ group: 'Open project', label: p.name, ic: p.live ? '↗' : '⎇', hint: p.live ? 'live site' : 'source', run: open(p.url) }));
    $$('#github-repo-track .repo-card:not([aria-hidden])').forEach((a) => {
      const name = $('.repo-name', a).textContent.trim();
      cmds.push({ group: 'Repositories', label: name, ic: '⎇', hint: 'github', run: open(a.href) });
    });
    (OPS.channels || []).forEach((c) => cmds.push({ group: 'Channels', label: c.label, ic: '@', hint: 'open', run: open(c.url) }));
    return cmds;
  };

  const render = () => {
    const term = q.value.trim().toLowerCase();
    const words = term.split(/\s+/).filter(Boolean);
    items = commands().filter((c) => {
      const hay = `${c.group} ${c.label} ${c.hint}`.toLowerCase();
      return words.every((w) => hay.includes(w));
    });
    active = Math.min(active, Math.max(0, items.length - 1));
    list.innerHTML = '';
    if (!items.length) {
      list.innerHTML = '<li class="pal-empty">no command matches — try "email", "poker" or "pipeline"</li>';
      q.removeAttribute('aria-activedescendant');
      return;
    }
    let group = '';
    items.forEach((c, i) => {
      if (c.group !== group) {
        group = c.group;
        const g = document.createElement('li');
        g.className = 'pal-group';
        g.setAttribute('role', 'presentation');
        g.textContent = group;
        list.appendChild(g);
      }
      const li = document.createElement('li');
      li.className = 'pal-item';
      li.id = `pal-${i}`;
      li.setAttribute('role', 'option');
      li.setAttribute('aria-selected', i === active);
      const ic = document.createElement('span'); ic.className = 'ic'; ic.textContent = c.ic;
      const lb = document.createElement('span'); lb.textContent = c.label;
      const hn = document.createElement('span'); hn.className = 'hint'; hn.textContent = c.hint;
      li.append(ic, lb, hn);
      li.addEventListener('mousemove', () => { if (active !== i) { active = i; mark(); } });
      li.addEventListener('click', () => run(i));
      list.appendChild(li);
    });
    mark();
  };
  const mark = () => {
    $$('.pal-item', list).forEach((li) => li.setAttribute('aria-selected', li.id === `pal-${active}`));
    const cur = $(`#pal-${active}`);
    if (cur) { q.setAttribute('aria-activedescendant', cur.id); cur.scrollIntoView({ block: 'nearest' }); }
  };
  const run = (i) => { const c = items[i]; if (!c) return; closePal(); c.run(); };
  const openPal = () => {
    lastFocus = document.activeElement;
    pal.hidden = false;
    q.value = '';
    active = 0;
    render();
    q.focus();
    document.body.style.overflow = 'hidden';
  };
  const closePal = () => {
    pal.hidden = true;
    document.body.style.overflow = '';
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  };
  $$('[data-palette-open]').forEach((b) => b.addEventListener('click', openPal));
  pal.addEventListener('click', (e) => { if (e.target === pal) closePal(); });
  q.addEventListener('input', () => { active = 0; render(); });
  q.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown') { e.preventDefault(); active = (active + 1) % Math.max(1, items.length); mark(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); active = (active - 1 + items.length) % Math.max(1, items.length); mark(); }
    else if (e.key === 'Enter') { e.preventDefault(); run(active); }
    else if (e.key === 'Escape') { e.preventDefault(); closePal(); }
    else if (e.key === 'Tab') { e.preventDefault(); } // keep focus inside the dialog
  });
  document.addEventListener('keydown', (e) => {
    const typing = /INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName) || document.activeElement.isContentEditable;
    if ((e.key === 'k' || e.key === 'K') && (e.ctrlKey || e.metaKey)) {
      e.preventDefault();
      if (pal.hidden) openPal(); else closePal();
    } else if (e.key === '/' && !typing && pal.hidden) {
      e.preventDefault();
      openPal();
    }
  });
})();
