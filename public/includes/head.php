<?php
/*
  Shared <head> fragment. Stand-in for the site include of the same name.

  The raffle page includes this inside <head>, after its own <title>, and
  expects three things from it:

    h()            the HTML escaper (escape.php)
    cms_block()    page copy from a content manager; here every call returns
                   its fallback, which is the page's own wording
    pw_light_css() prints the <link> for a *.light.css companion, stamped with
                   the file's mtime so a long cache never serves a stale copy,
                   and prints nothing when the file is missing

  It also sets the theme attribute before first paint (dark by default, light
  when the visitor picked it) and declares --pw-chrome-h, the height of the
  fixed nav bar that nav.php draws, so the page can pad itself under it.
*/
require_once __DIR__ . '/escape.php';

if (!function_exists('cms_block')) {
    function cms_block(string $key, string $fallback = ''): string { return $fallback; }
    function cms_text(string $key, string $fallback = ''): string { return $fallback; }
}

if (!function_exists('pw_light_css')) {
    function pw_light_css(string $webPath): void {
        $fs = ($_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__)) . $webPath;
        if (!is_file($fs)) return;
        echo '<link rel="stylesheet" href="' . h($webPath) . '?v=' . (int) @filemtime($fs) . '">' . "\n";
    }
}
?>
<script>
(function () {
  var d = document.documentElement, t = null;
  try { t = localStorage.getItem('pw-theme'); } catch (e) {}
  d.setAttribute('data-theme', t === 'light' ? 'light' : 'dark');
})();
</script>
<meta name="color-scheme" content="dark light">
<meta name="theme-color" content="#050505">
<style>
  :root { --pw-chrome-h: 44px; }
  .pw-nav { position: fixed; inset: 0 0 auto 0; height: var(--pw-chrome-h); z-index: 50;
            display: flex; align-items: center; gap: 1rem; padding: 0 1rem; box-sizing: border-box;
            background: #050505; color: #F2EDE1; border-bottom: 1px solid rgba(242,237,225,.12);
            font: 500 .8rem/1 system-ui, sans-serif; letter-spacing: .08em; text-transform: uppercase; }
  .pw-nav a { color: inherit; text-decoration: none; opacity: .8; }
  .pw-nav a:hover, .pw-nav a[aria-current] { opacity: 1; }
  .pw-nav__brand { font-weight: 700; margin-right: auto; }
  .pw-nav__theme { background: none; border: 1px solid rgba(242,237,225,.3); color: inherit;
                   border-radius: 4px; padding: .3rem .6rem; cursor: pointer; font: inherit; }
  html[data-theme="light"] .pw-nav { background: #efeadf; color: #1a1712; border-color: rgba(26,23,18,.16); }
</style>
