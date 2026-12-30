// Book photos: shrink big phone photos before they upload, and show a preview.
(function () {
  'use strict';
  var MAX_SIDE = 1600;   // plenty for reading a title page, and small enough to upload quickly
  var QUALITY = 0.85;

  function preview(kind, file) {
    var box = document.querySelector('[data-preview="' + kind + '"]');
    if (!box) return;
    box.innerHTML = '';
    var img = document.createElement('img');
    img.alt = 'New photo';
    img.src = URL.createObjectURL(file);
    box.appendChild(img);
  }

  async function shrink(file) {
    if (!window.createImageBitmap || !window.DataTransfer) return null;
    var bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
    var scale = Math.min(1, MAX_SIDE / Math.max(bmp.width, bmp.height));
    if (scale === 1 && file.size < 1500000 && file.type === 'image/jpeg') { bmp.close(); return null; }
    var canvas = document.createElement('canvas');
    canvas.width = Math.round(bmp.width * scale);
    canvas.height = Math.round(bmp.height * scale);
    canvas.getContext('2d').drawImage(bmp, 0, 0, canvas.width, canvas.height);
    bmp.close();
    var blob = await new Promise(function (res) { canvas.toBlob(res, 'image/jpeg', QUALITY); });
    if (!blob) return null;
    return new File([blob], (file.name || 'photo').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
  }

  document.querySelectorAll('input[type=file][data-photo]').forEach(function (input) {
    input.addEventListener('change', async function () {
      var file = input.files && input.files[0];
      if (!file) return;
      var kind = input.getAttribute('data-photo');
      try {
        var small = await shrink(file);
        if (small) {
          var dt = new DataTransfer();
          dt.items.add(small);
          input.files = dt.files;
          file = small;
        }
      } catch (e) {
        // The browser couldn't read it here; the original photo uploads instead.
      }
      preview(kind, file);
    });
  });
})();
