/* Unified review workbench: outstanding complaints/reports, independent of the open tab. */
(() => {
  'use strict';
  const API = window.ReviewAPI;
  const rcFrame = document.getElementById('rcFrame');
  const kwxFrame = document.getElementById('kwxFrame');
  const rcBadge = document.querySelector('[data-report-count="rc"]');
  const kwxBadge = document.querySelector('[data-report-count="kwx"]');
  if (!API || !rcFrame || !kwxFrame || !rcBadge || !kwxBadge) return;

  // kwxOrigin comes from the workbench's existing, trusted KWX proxy configuration.
  const countPath = '/api/operat/ReporthandV2.php?count_only=1';
  const sources = ['rc', 'xh', 'kwx'];
  const labels = {rc: 'RC物联', xh: '星河远控', kwx: 'KWX'};
  const state = Object.fromEntries(sources.map(source => [source, {
    count: null, status: 'loading', running: false, queued: false
  }]));

  function sourceText(source) {
    const item = state[source];
    if (item.count === null) return labels[source] + '：' + (item.status === 'loading' ? '正在获取' : '暂时无法获取');
    return labels[source] + '：' + item.count + ' 条' + (item.status === 'stale' ? '（上次获取，暂未更新）' : '');
  }

  function renderBadge(badge, members) {
    const ready = members.every(source => state[source].count !== null);
    const failed = members.some(source => ['stale', 'unavailable'].includes(state[source].status));
    const sum = ready ? members.reduce((total, source) => total + state[source].count, 0) : null;
    // 正常情况下只有大于 0 才显示角标；加载期间也不闪现空角标。
    // 获取异常时保留灰色旧数量，旧数量为 0 时显示横杠而不是 0。
    badge.hidden = !failed && (!ready || sum === 0);
    badge.textContent = ready && sum > 0 ? String(sum) : failed ? '—' : '';
    badge.dataset.state = failed ? (ready ? 'stale' : 'unavailable') : ready ? 'ready' : 'loading';
    const detail = members.map(sourceText).join('；');
    badge.title = '待处理投诉举报（未处理＋处理中）：' + detail;
    badge.setAttribute('aria-label', badge.title);
  }

  function render() {
    renderBadge(rcBadge, ['rc', 'xh']);
    renderBadge(kwxBadge, ['kwx']);
  }

  async function pollSource(source) {
    const item = state[source];
    if (item.running) { item.queued = true; return; }
    item.running = true;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 20000);
    try {
      // KWX uses its own SSO session cookie on the existing same-site proxy.
      const response = source === 'kwx'
        ? await fetch(kwxOrigin + countPath, {credentials: 'include', cache: 'no-store', signal: controller.signal})
        : await API.request(source, countPath, {signal: controller.signal});
      if (!response.ok) throw new Error('HTTP ' + response.status);
      const result = await response.json();
      const count = result && result.count;
      if (!result || Number(result.code) !== 0 || !Number.isSafeInteger(count) || count < 0) {
        throw new Error('待处理数量接口返回无效数据');
      }
      item.count = count;
      item.status = 'ready';
    } catch (error) {
      // If one platform is unavailable, never substitute zero or show an incomplete combined total.
      item.status = item.count === null ? 'unavailable' : 'stale';
      console.warn(labels[source] + ' 投诉举报数量获取失败', error);
    } finally {
      clearTimeout(timeout);
      item.running = false;
      render();
      if (item.queued) { item.queued = false; setTimeout(() => pollSource(source), 0); }
    }
  }

  function pollAll() {
    sources.forEach(pollSource);
  }

  // Only accept refresh signals from the actual reviewed frames and their expected origins.
  window.addEventListener('message', event => {
    if (!event.data || event.data.type !== 'review-report-count-refresh') return;
    if (event.origin === location.origin && event.source === rcFrame.contentWindow) {
      if (event.data.platform === 'rc' || event.data.platform === 'xh') pollSource(event.data.platform);
      else { pollSource('rc'); pollSource('xh'); }
    } else if (event.origin === kwxOrigin && event.source === kwxFrame.contentWindow) {
      pollSource('kwx');
    }
  });

  // KWX may not yet have its SSO cookie at first load; retry when its iframe finishes.
  kwxFrame.addEventListener('load', () => pollSource('kwx'));
  rcFrame.addEventListener('load', () => { pollSource('rc'); pollSource('xh'); });
  document.querySelectorAll('[data-action="reload"]').forEach(button => {
    button.addEventListener('click', () => {
      if (button.dataset.system === 'kwx') pollSource('kwx');
      else { pollSource('rc'); pollSource('xh'); }
    });
  });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) pollAll(); });
  render();
  pollAll();
  setInterval(() => { if (!document.hidden) pollAll(); }, 30000);
})();
