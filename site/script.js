// Fills download links and sizes from the latest GitHub release, and points the
// main button at the right installer for the visitor's OS. Every link already
// works without JavaScript (it falls back to the releases page).
(() => {
  const REPO = 'kv4u/MoveZ';

  const MATCHERS = {
    win: (n) => /^MoveZ-Setup-.*\.exe$/.test(n),
    'mac-arm64': (n) => /-mac-arm64\.dmg$/.test(n),
    'mac-x64': (n) => /-mac-x64\.dmg$/.test(n),
    linux: (n) => /\.AppImage$/.test(n),
    phar: (n) => n === 'movez.phar',
    vsix: (n) => n === 'movez-vscode.vsix',
  };

  const LABELS = {
    win: 'Download for Windows',
    'mac-arm64': 'Download for macOS',
    'mac-x64': 'Download for macOS (Intel)',
    linux: 'Download for Linux',
  };

  function detectPlatform() {
    const ua = navigator.userAgent;
    const platform = (navigator.userAgentData && navigator.userAgentData.platform) || navigator.platform || '';
    if (/Win/i.test(platform) || /Windows/i.test(ua)) return 'win';
    if (/Mac/i.test(platform) || /Mac OS X/i.test(ua)) {
      // Browsers don't reliably expose Apple Silicon vs Intel; Apple Silicon is the default today
      return 'mac-arm64';
    }
    if (/Linux/i.test(platform) && !/Android/i.test(ua)) return 'linux';
    return null;
  }

  const formatSize = (bytes) => (bytes >= 1e6 ? `${Math.round(bytes / 1e6)} MB` : `${Math.max(1, Math.round(bytes / 1e3))} KB`);

  function apply(release) {
    document.querySelectorAll('[data-version]').forEach((el) => { el.textContent = release.tag_name; });

    const assets = {};
    for (const [key, match] of Object.entries(MATCHERS)) {
      const asset = release.assets.find((a) => match(a.name));
      if (asset) assets[key] = asset;
    }

    document.querySelectorAll('[data-asset]').forEach((card) => {
      const asset = assets[card.dataset.asset];
      if (!asset) return;
      card.href = asset.browser_download_url;
      const size = card.querySelector('[data-size]');
      if (size) size.textContent = formatSize(asset.size);
    });

    const platform = detectPlatform();
    const primary = document.querySelector('[data-primary-download]');
    if (platform && assets[platform] && primary) {
      primary.href = assets[platform].browser_download_url;
      primary.querySelector('[data-primary-label]').textContent = LABELS[platform];
      document.querySelector(`[data-asset="${platform}"]`)?.classList.add('mine');
      const note = document.querySelector('[data-primary-note]');
      if (note) note.textContent = `${release.tag_name}, ${formatSize(assets[platform].size)}. Free and open source, for Windows, macOS and Linux`;
    }
  }

  fetch(`https://api.github.com/repos/${REPO}/releases/latest`, { headers: { Accept: 'application/vnd.github+json' } })
    .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`GitHub API ${r.status}`))))
    .then(apply)
    .catch(() => { /* keep the static fallback links */ });
})();

// The swap card: turns two tools and two switches into the command that does it.
(() => {
  const form = document.querySelector('[data-swap]');
  if (!form) return;

  const INITIALS = { cursor: 'Cu', 'claude-code': 'Cl', codex: 'Cx', 'copilot-cli': 'Co', cline: 'Cn', continue: 'Ct' };
  const { from, to, machine, encrypt } = form.elements;
  const box = form.querySelector('[data-cmd]');
  const copy = form.querySelector('[data-copy]');
  let previous = { from: from.value, to: to.value };

  // [heading, command] pairs; the heading says where to run it
  function commands() {
    if (!machine.checked) return [['', `movez transfer --from=${from.value} --to=${to.value}`]];
    const lock = encrypt.checked;
    return [
      ['On this computer', `movez export --tool=${from.value} --output=sessions.cbz${lock ? ' --encrypt\nmovez key:export --output=movez.key' : ''}`],
      ['On the other one', `${lock ? 'movez key:import --file=movez.key\n' : ''}movez import --input=sessions.cbz --tool=${to.value}`],
    ];
  }

  function render() {
    for (const el of [from, to]) {
      const av = form.querySelector(`[data-av="${el.name}"]`);
      av.className = `av ${el.value}`;
      av.textContent = INITIALS[el.value];
    }
    form.querySelector('[data-needs-machine]').hidden = !machine.checked;
    const list = commands();
    box.replaceChildren(...list.map(([where, text]) => {
      const div = document.createElement('div');
      if (where) div.append(Object.assign(document.createElement('p'), { textContent: where }));
      const pre = document.createElement('pre');
      const code = document.createElement('code');
      for (const part of text.split(/(\s)/)) {
        code.append(/\s/.test(part) ? part : Object.assign(document.createElement('span'), { textContent: part }));
      }
      pre.append(code);
      div.append(pre);
      return div;
    }));
    copy.textContent = list.length > 1 ? 'Copy commands' : 'Copy command';
  }

  form.addEventListener('change', (e) => {
    // Moving a tool's sessions to itself only makes sense on another computer
    if (from.value === to.value && !machine.checked) {
      const other = e.target === from ? to : from;
      const swapped = e.target === machine ? Object.keys(INITIALS).find((t) => t !== from.value) : previous[e.target.name];
      other.value = swapped;
    }
    previous = { from: from.value, to: to.value };
    render();
  });
  form.querySelector('[data-flip]').addEventListener('click', (e) => {
    [from.value, to.value] = [to.value, from.value];
    previous = { from: from.value, to: to.value };
    e.currentTarget.classList.toggle('on');
    render();
  });
  copy.addEventListener('click', async () => {
    const text = commands().map(([where, c]) => (where ? `# ${where}\n${c}` : c)).join('\n\n');
    try {
      await navigator.clipboard.writeText(text);
      copy.textContent = 'Copied';
    } catch {
      getSelection().selectAllChildren(box);
      copy.textContent = 'Selected, press Ctrl+C';
    }
    setTimeout(render, 1800);
  });
  form.addEventListener('submit', (e) => e.preventDefault());
  render();   // the browser may have restored earlier choices
})();

// Screens of the desktop app
(() => {
  const viewer = document.querySelector('[data-viewer]');
  if (!viewer) return;

  const tabs = [...viewer.querySelectorAll('[role=tab]')];
  const panel = viewer.querySelector('[role=tabpanel]');
  const img = panel.querySelector('img');

  function show(tab) {
    tabs.forEach((t) => {
      t.setAttribute('aria-selected', String(t === tab));
      t.tabIndex = t === tab ? 0 : -1;
    });
    panel.setAttribute('aria-labelledby', tab.id);
    img.height = Number(tab.dataset.h);
    img.src = `screenshots/${tab.dataset.img}.webp`;
    img.alt = tab.dataset.alt;
    panel.scrollLeft = 0;
  }

  tabs.forEach((tab, i) => {
    tab.addEventListener('click', () => show(tab));
    tab.addEventListener('keydown', (e) => {
      const step = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
      if (!step) return;
      const next = tabs[(i + step + tabs.length) % tabs.length];
      next.focus();
      show(next);
    });
  });
})();
