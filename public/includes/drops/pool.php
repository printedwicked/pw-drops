<?php
/**
 * /includes/drops/pool.php — editing a running lot's item pool.
 * =============================================================
 *
 * WHY THIS EXISTS. Every app writes its item pool once, inside newLot() /
 * newGame() / newDrop(), and never again. So a pool is a snapshot of the
 * catalogue as it stood the day that lot opened. Add 22 items to `catalog`
 * three weeks later and every lot already
 * running keeps offering the nine it was born with, silently, with nothing
 * anywhere to say why. The only fix was hand-written SQL.
 *
 * THE ONE RULE THAT IS NOT OBVIOUS, and the reason this file validates rather
 * than trusting the caller:
 *
 *     An EMPTY pool does not mean "every item". It means "every UNRESTRICTED
 *     item" — poolFor() falls back to
 *         SELECT slug FROM catalog WHERE kind=? AND retired=0 AND restricted=0
 *     while the browser's itemsInPool(null) returns ALL of ITEMS, restricted
 *     included.
 *
 * So clearing a pool to "open it up" produces a picker offering 31 items and a
 * server accepting 28, with the three restricted ones silently swapped out
 * behind the buyer at save time. That is why saving an empty pool is refused
 * here with an explanation rather than quietly accepted.
 *
 * REMOVING AN ITEM SOMEBODY IS HOLDING is allowed and deliberately changes
 * nothing for them. The pool governs the PICKER, not rendering: figures.js
 * draws from the full ITEMS list, which is already how retired colour caps
 * keep rendering for figures saved wearing them. Nobody's figure changes under
 * them mid-auction; the item simply stops being offered to anyone new.
 */

/**
 * Replace a lot's / game's / drop's item pool wholesale.
 *
 * @param  string   $table  the app's options table  (auc_lot_options, game_options, …)
 * @param  string   $fk     its parent column        (lot_id, game_id, …)
 * @param  int      $refId  the row being edited
 * @param  string[] $slugs  catalog slugs, as the browser sent them
 * @return string[]         the pool as it now stands, in catalogue order
 */
function poolReplace(string $table, string $fk, int $refId, array $slugs): array
{
    /* Whitelist the table and column. Both are hard-coded at every call site,
       but they are concatenated into SQL below — so they are checked here too
       rather than trusted, because the day someone passes one of these from a
       request is the day that stops being a formality. */
    $allowed = [
        'auc_lot_options' => 'lot_id',
        'game_options'    => 'game_id',
        'drp_options'     => 'drop_id',
        'lc_options'      => 'round_id',
        'psh_options'     => 'run_id',
    ];
    if (!isset($allowed[$table]) || $allowed[$table] !== $fk) {
        fail('Unknown pool table.', 500);
    }

    /* Clean the input before it goes anywhere near the database. */
    $want = [];
    foreach ($slugs as $s) {
        if (!is_string($s)) continue;
        $s = trim($s);
        if ($s !== '' && !in_array($s, $want, true)) $want[] = $s;
    }
    if (!$want) {
        fail('Pick at least one item. An empty pool does not mean "everything" — '
           . 'it means "everything except the restricted ones", which would show '
           . 'more in the picker than the server will accept.');
    }

    $pdo = db();

    /* Resolve slugs to ids, and refuse the whole save if any slug is not a
       real, un-retired item. Partial success here would leave you looking at a
       pool you did not choose. */
    $in   = implode(',', array_fill(0, count($want), '?'));
    $st   = $pdo->prepare("SELECT id, slug FROM catalog
                            WHERE kind = 'item' AND retired = 0 AND slug IN ($in)");
    $st->execute($want);
    $found = $st->fetchAll(PDO::FETCH_KEY_PAIR);          // id => slug
    $have  = array_values($found);
    $miss  = array_values(array_diff($want, $have));
    if ($miss) {
        fail('Not items this catalogue has: ' . implode(', ', array_slice($miss, 0, 6))
           . (count($miss) > 6 ? ' …' : ''));
    }

    /* One transaction: the pool is never briefly empty, and a failure halfway
       leaves the old pool exactly as it was rather than a half-written one. */
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM $table WHERE $fk = ?")->execute([$refId]);
        $ins = $pdo->prepare("INSERT INTO $table ($fk, catalog_id) VALUES (?, ?)");
        foreach (array_keys($found) as $catalogId) $ins->execute([$refId, $catalogId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return poolFor($table, $fk, $refId, 'item');
}

/**
 * Everything the editor needs in one call: every item the catalogue has, and
 * which of them this lot currently offers.
 *
 * `restricted` is passed through rather than filtered, because an explicit
 * pool may absolutely contain restricted items. The flag is
 * for the operator's eyes, so the UI can mark them.
 */
function poolEditorState(string $table, string $fk, int $refId): array
{
    $rows = db()->query("SELECT slug, label, restricted FROM catalog
                          WHERE kind = 'item' AND retired = 0
                          ORDER BY sort_order, id")->fetchAll();
    $on = poolFor($table, $fk, $refId, 'item');
    return [
        'items' => array_map(static fn($r) => [
            'slug'       => $r['slug'],
            'label'      => $r['label'],
            'restricted' => (bool)$r['restricted'],
            'on'         => in_array($r['slug'], $on, true),
        ], $rows),
        'chosen' => count($on),
        'total'  => count($rows),
    ];
}
