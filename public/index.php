<?php
/*
  The landing page: one link to each machine. A site that already has a home
  page can delete this file; nav.php's "Drops" and hidden.php's "See what is
  running" link here.
*/
$machines = [
    'auction'  => ['Stick Auction', 'an ascending auction for one lot'],
    'chicken'  => ['Chicken', 'a Dutch auction: the price falls until someone claims it'],
    'lastcall' => ['Last Call', 'a sealed-bid, second-price auction'],
    'wall'     => ['Push the Wall', 'a group buy: the price falls as the wall fills'],
    'raffle'   => ['Ticket Wall', 'a raffle board with a draw anyone can check'],
];
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Drops</title>
<style>:root{color-scheme:dark}body{background:#0b0b0e;color:#8b857a;font:16px/1.7 system-ui,sans-serif;margin:0;padding:48px 24px}
main{max-width:560px;margin:0 auto}h1{color:#e8c98a;font-size:19px;letter-spacing:.08em;text-transform:uppercase}
a{color:#e8c98a}li{margin:6px 0}</style></head>
<body><main><h1>Drops</h1><ul>
<?php foreach ($machines as $slug => [$name, $what]): ?>
  <li><a href="/drops/<?= $slug ?>/"><?= $name ?></a>: <?= $what ?></li>
<?php endforeach; ?>
</ul></main></body></html>
