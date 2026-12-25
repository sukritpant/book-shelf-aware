<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require_login();

page_header('Scan', 'scan');
?>
<div id="app" data-csrf="<?= e(csrf_token()) ?>">
<h1>Scan books</h1>

<section class="scan-controls">
  <label class="stacked">New books go to
    <select id="defaultLoc"><?= location_options(null) ?></select>
  </label>
  <details class="quick-loc">
    <summary>New location</summary>
    <div class="row">
      <input id="newLocName" placeholder="e.g. Box 7" maxlength="150" aria-label="Location name">
      <select id="newLocKind" aria-label="Type">
        <?php foreach (LOCATION_KINDS as $k => $kd): ?>
          <option value="<?= $k ?>"<?= $k === 'box' ? ' selected' : '' ?>><?= e($kd['label']) ?></option>
        <?php endforeach; ?>
      </select>
      <select id="newLocParent" aria-label="Inside"><option value="">— Top level —</option><?= location_options(null, false) ?></select>
      <button type="button" class="btn" id="newLocBtn">Create</button>
    </div>
  </details>

  <form id="scanForm" class="scan-form" autocomplete="off">
    <input id="code" name="code" autofocus enterkeyhint="search"
           placeholder="Scan a barcode, type an ISBN, or search a title" aria-label="Barcode, ISBN or title">
    <button type="submit" class="btn primary">Look up</button>
  </form>

  <div class="row">
    <button type="button" class="btn big" id="camBtn">Use camera</button>
    <label class="check"><input type="checkbox" id="continuous" checked> Keep scanning after each book</label>
    <label class="check"><input type="checkbox" id="quickAdd"> Quick add: save new books straight away</label>
  </div>
  <p id="camNote" class="muted small" hidden></p>
</section>

<div id="camWrap" class="cam" hidden role="dialog" aria-modal="true" aria-label="Camera scanner">
  <video id="video" playsinline muted></video>
  <div class="reticle"></div>
  <div class="cam-bar">
    <div class="cam-text">
      <span class="cam-title">Point at a barcode</span>
      <span class="cam-dest" id="camDest"></span>
    </div>
    <button type="button" class="btn cam-stop" id="camStop">Close camera</button>
  </div>
</div>

<div id="sheet" class="sheet-backdrop" hidden>
  <div class="sheet" role="dialog" aria-modal="true" aria-label="Scan result">
    <button type="button" class="sheet-close" id="sheetClose" aria-label="Close">×</button>
    <div id="result" aria-live="polite"></div>
  </div>
</div>

<section class="listing" id="historyCard" hidden>
  <h2>This session</h2>
  <ul id="history" class="history"></ul>
</section>
</div>
<?php page_footer(['assets/suggest.js', 'assets/scan.js']); ?>
