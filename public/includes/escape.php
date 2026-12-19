<?php
/*
  The one HTML escaper. Stand-in for the site include of the same name: the
  raffle pages only need h().

      require_once __DIR__ . '/../../includes/escape.php';
      <p><?= h($name) ?></p>

  h() is for HTML text and for QUOTED attribute values (either quote style).
  It returns the escaped string; it never echoes. null becomes ''. Invalid
  UTF-8 is replaced with U+FFFD rather than turning the whole value into ''.
  It is NOT enough for an unquoted attribute, a user-supplied URL, a value
  inside <script> (use json_encode with JSON_HEX_* there) or CSS.
*/

if (!function_exists('h')) {
    function h(mixed $v): string
    {
        return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
