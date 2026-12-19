<?php
/*
  Site chrome: one fixed bar at the top of the page. Stand-in for the site
  include of the same name. Height is --pw-chrome-h (head.php); the page pads
  itself by that much. The theme button flips <html data-theme> and remembers
  the choice in localStorage 'pw-theme', which head.php reads on the next load.
*/
require_once __DIR__ . '/escape.php';
$pw_path = strtok($_SERVER['REQUEST_URI'] ?? '/', '?') ?: '/';
$pw_machines = ['auction' => 'Stick Auction', 'chicken' => 'Chicken', 'lastcall' => 'Last Call',
                'wall' => 'Push the Wall', 'raffle' => 'Ticket Wall'];
?>
<nav class="pw-nav" aria-label="Site">
  <a class="pw-nav__brand" href="/">Drops</a>
<?php foreach ($pw_machines as $pw_slug => $pw_label): ?>
  <a href="/drops/<?= $pw_slug ?>/"<?= str_contains($pw_path, "/drops/$pw_slug/") ? ' aria-current="page"' : '' ?>><?= $pw_label ?></a>
<?php endforeach; ?>
  <button type="button" class="pw-nav__theme" data-pw-theme aria-label="Switch light or dark theme">Theme</button>
</nav>
<script>
(function () {
  var b = document.querySelector('[data-pw-theme]');
  if (!b) return;
  b.addEventListener('click', function () {
    var d = document.documentElement, next = d.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
    d.setAttribute('data-theme', next);
    try { localStorage.setItem('pw-theme', next); } catch (e) {}
  });
})();
</script>
