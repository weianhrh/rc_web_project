/* Independent image/text review reminders in the RC/XH and KWX workbench panes. */
(() => {
  'use strict';
  const API = window.ReviewAPI;
  const workbench = window.ReviewWorkbench;
  if (!API || !workbench) return;

  const label = {rc:'RC物联', xh:'星河远控', kwx:'KWX'};
  const countId = {rc:'pendingRcCount', xh:'pendingXhCount', kwx:'pendingKwxCount'};
  function createGroup(config) {
    const dialog = document.getElementById(config.dialogId);
    const later = document.getElementById(config.laterId);
    const go = document.getElementById(config.goId);
    const frame = document.getElementById(config.frameId);
    if (!dialog || !later || !go || !frame) return;
    const sources = config.sources;
    const state = Object.fromEntries(sources.map(source => [source, {count:null, keys:new Set()}]));
    const acknowledged = Object.fromEntries(sources.map(source => [source, {count:0, keys:new Set()}]));
    let polling = false, queued = false;

    function acknowledge() {
      sources.forEach(source => {
        if (state[source].count === null) return;
        acknowledged[source] = {count:state[source].count, keys:new Set(state[source].keys)};
      });
    }
    function close() { dialog.hidden = true; }
    function update() {
      sources.forEach(source => {
        const count = state[source].count;
        document.getElementById(countId[source]).textContent = label[source] + '：' + (count === null ? '待获取' : count + ' 条');
      });
      if (config.currentModule() === 'image') { acknowledge(); close(); return; }
      const fresh = sources.some(source => {
        const current = state[source], seen = acknowledged[source];
        return current.count > 0 && (current.count > seen.count || [...current.keys].some(key => !seen.keys.has(key)));
      });
      // No global focus changes or modal focus trap: the other platform stays usable.
      dialog.hidden = !fresh;
    }
    function record(source, data) {
      const rawCount = data && data.count;
      const count = typeof rawCount === 'number' ? rawCount : typeof rawCount === 'string' && /^\d+$/.test(rawCount) ? Number(rawCount) : NaN;
      if (!data || Number(data.code) !== 0 || !Number.isSafeInteger(count) || count < 0) throw new Error(data && data.msg || '待审数量无效');
      const rows = Array.isArray(data.data) ? data.data : [];
      const keys = source === 'kwx' && Array.isArray(data.keys)
        ? new Set(data.keys.filter(key => typeof key === 'string'))
        : new Set(rows.filter(row => row && typeof row === 'object').map(row => JSON.stringify([
          row.review_type || '', row.review_id || '', row.id ?? '', row.image_url || '', row.upload_time || ''
        ])));
      state[source] = {count, keys};
      // Clear seen entries when completed; new or replaced review items can remind again.
      const seen = acknowledged[source];
      seen.count = Math.min(seen.count, count);
      seen.keys = new Set([...seen.keys].filter(key => keys.has(key)));
      update();
    }

    async function poll() {
      if (polling) { queued = true; return; }
      polling = true;
      try {
        await Promise.allSettled(sources.map(async source => {
          const controller = new AbortController();
          const timeout = setTimeout(() => controller.abort(), 20000);
          try {
            const response = source === 'kwx'
              ? await fetch(kwxOrigin + '/api/venue/getPendingImages.php?count_only=1', {credentials:'include', cache:'no-store', signal:controller.signal})
              : await API.request(source, '/api/venue/getPendingImages.php', {signal:controller.signal});
            if (!response.ok) throw new Error('HTTP ' + response.status);
            record(source, await response.json());
          } catch (error) {
            // A failed platform keeps its previous count; do not treat failures as empty queues.
            console.warn(source.toUpperCase() + ' 图文待审提醒检查失败', error);
          } finally { clearTimeout(timeout); }
        }));
      } finally {
        polling = false;
        if (queued) { queued = false; setTimeout(poll, 0); }
      }
    }

    later.addEventListener('click', () => { acknowledge(); close(); });
    go.addEventListener('click', () => { acknowledge(); close(); config.openImageReview(); });
    // Escape works only when interacting with this specific reminder.
    dialog.addEventListener('keydown', event => {
      if (event.key === 'Escape' && !dialog.hidden) { event.preventDefault(); acknowledge(); close(); }
    });
    window.addEventListener(config.moduleEvent, () => { update(); poll(); });
    window.addEventListener('message', event => {
      if (event.origin !== config.origin || event.source !== frame.contentWindow || !event.data) return;
      if (event.data.type === 'image-card-count' || event.data.type === 'text-card-count') poll();
    });
    // Retry after iframe SSO/navigation, and resume on return to the tab.
    frame.addEventListener('load', poll);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
    poll();
    setInterval(() => { if (!document.hidden) poll(); }, 30000);
  }

  createGroup({
    sources:['rc','xh'], dialogId:'pendingReviewDialog', laterId:'pendingReviewLater', goId:'pendingReviewGo',
    frameId:'rcFrame', origin:location.origin, moduleEvent:'review-left-module-change',
    currentModule:workbench.currentLeftModule, openImageReview:workbench.openImageReview
  });
  createGroup({
    sources:['kwx'], dialogId:'pendingKwxReviewDialog', laterId:'pendingKwxReviewLater', goId:'pendingKwxReviewGo',
    frameId:'kwxFrame', origin:kwxOrigin, moduleEvent:'review-right-module-change',
    currentModule:workbench.currentRightModule, openImageReview:workbench.openKwxImageReview
  });
})();
