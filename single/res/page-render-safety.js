(function (root) {
  'use strict';
  function text(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
      return {'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'}[character];
    });
  }
  function image(value) {
    var raw = String(value == null ? '' : value).trim();
    if (!raw || /[\u0000-\u001f\u007f]/.test(raw)) return '';
    if (/^data:image\/(?:png|jpe?g|gif|webp);base64,[a-z0-9+/=]+$/i.test(raw)) return raw;
    try {
      var url = new URL(raw, document.baseURI);
      if ((url.protocol === 'https:' || url.protocol === 'http:') && !url.username && !url.password) return url.href;
    } catch (error) {}
    return '';
  }
  root.RcSafeUI = Object.freeze({text:text, image:image});
})(window);
