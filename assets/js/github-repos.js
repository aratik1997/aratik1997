// Refreshes the "Live from GitHub" carousel from GitHub itself on every page
// open. The server renders its own cached copy first; this asks GitHub from
// the visitor's browser (each visitor has their own API allowance, unlike the
// shared server IP) and redraws only if the list has changed.
(() => {
  const section = document.getElementById('github-repos');
  const track = document.getElementById('github-repo-track');
  if (!section || !track || !window.fetch) return;

  const user = section.dataset.user;
  const colors = window.LANG_COLORS || {};

  const timeAgo = (iso) => {
    const d = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
    const units = [[31536000, 'year'], [2592000, 'month'], [604800, 'week'], [86400, 'day'], [3600, 'hour'], [60, 'minute']];
    for (const [secs, unit] of units) {
      if (d >= secs) {
        const n = Math.floor(d / secs);
        return `${n} ${unit}${n === 1 ? '' : 's'} ago`;
      }
    }
    return 'just now';
  };

  const el = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };


  const card = (repo, isCopy) => {
    const a = el('a', 'repo-card');
    a.href = repo.html_url;
    a.target = '_blank';
    a.rel = 'noopener';
    a.dataset.pushed = repo.pushed_at;
    if (isCopy) {
      a.setAttribute('aria-hidden', 'true');
      a.tabIndex = -1;
    }

    const title = el('span', 'repo-name', repo.name);

    const desc = el('span', 'repo-desc');
    if (repo.description) desc.textContent = repo.description;
    else desc.appendChild(el('span', 'dim', 'No description yet.'));

    const meta = el('span', 'repo-meta');
    if (repo.language) {
      const lang = el('span', 'lang');
      const dot = el('span', 'lang-dot');
      dot.style.background = colors[repo.language] || '#8B5CF6';
      lang.append(dot, document.createTextNode(repo.language));
      meta.appendChild(lang);
    }
    if (repo.stargazers_count > 0) meta.appendChild(el('span', '', `★ ${repo.stargazers_count}`));
    meta.appendChild(el('span', 'repo-time', `pushed ${timeAgo(repo.pushed_at)}`));

    a.append(title, desc, meta);
    return a;
  };

  fetch(`https://api.github.com/users/${encodeURIComponent(user)}/repos?type=owner&sort=pushed&per_page=100`, {
    headers: { Accept: 'application/vnd.github+json' },
  })
    .then((res) => (res.ok ? res.json() : Promise.reject(res.status)))
    .then((list) => {
      if (!Array.isArray(list)) return;
      const repos = list
        .filter((r) => r && !r.fork && !r.private && !r.archived)
        .sort((a, b) => String(b.pushed_at).localeCompare(String(a.pushed_at)));
      if (!repos.length) return;

      // Same repos, same order, no new pushes since the server drew them:
      // keep what is there, so the scrolling does not jump.
      const shown = [...track.querySelectorAll('.repo-card:not([aria-hidden])')].map((a) => `${a.href}@${a.dataset.pushed}`);
      const fresh = repos.map((r) => `${r.html_url}@${r.pushed_at}`);
      if (shown.join('|') === fresh.join('|')) return;

      const frag = document.createDocumentFragment();
      [false, true].forEach((isCopy) => repos.forEach((r) => frag.appendChild(card(r, isCopy))));
      track.replaceChildren(frag);

      document.getElementById('github-repo-count').textContent = repos.length;
      const kpi = document.getElementById('kpi-repos');
      if (kpi) kpi.textContent = repos.length;
      section.querySelector('.repo-marquee').style.setProperty('--repo-duration', `${Math.max(30, repos.length * 5)}s`);
      section.hidden = false;
    })
    .catch(() => {
      // GitHub unreachable or rate-limited for this visitor: the server's
      // copy (if any) stays as it is.
    });
})();
