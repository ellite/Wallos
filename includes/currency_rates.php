<?php
/*
  Exchange-rate lookups for price conversion.

  Rates change once a day at most, but conversion happens once per subscription,
  once per statistics row and once per calendar entry. Looking them up per row
  turns rendering a list into one query per item, so they are loaded once and
  answered from memory for the rest of the request.
*/

/**
 * Returns the exchange rates as [currency_id => rate].
 *
 * Passing a user id restricts the map to that user's currencies, matching the
 * lookups that filtered by user; omitting it covers every currency, matching
 * the lookups that resolved a currency by id alone.
 *
 * The map is cached per database connection, so a second connection — a test,
 * or a job that reopens the database — never sees another connection's rates.
 *
 * @param SQLite3  $db
 * @param int|null $userId
 * @return array<int, float>
 */
function wallos_currency_rates($db, $userId = null)
{
    // Keyed by the connection object itself: an id would be reused once a
    // connection is closed, and the next one would inherit stale rates.
    static $cache = null;

    if ($cache === null) {
        $cache = new WeakMap();
    }

    $key = $userId === null ? 'all' : (int) $userId;
    $connectionRates = $cache[$db] ?? [];

    if (isset($connectionRates[$key])) {
        return $connectionRates[$key];
    }

    $rates = [];

    if ($userId === null) {
        $stmt = $db->prepare('SELECT id, rate FROM currencies');
    } else {
        $stmt = $db->prepare('SELECT id, rate FROM currencies WHERE user_id = :userId');
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    }

    $result = $stmt ? $stmt->execute() : false;

    while ($result && $row = $result->fetchArray(SQLITE3_ASSOC)) {
        $rates[(int) $row['id']] = (float) $row['rate'];
    }

    $connectionRates[$key] = $rates;
    $cache[$db] = $connectionRates;

    return $rates;
}

/**
 * Restates a user's stored rates against a new main currency.
 *
 * Rates are units per one main currency, so without this a change of main
 * currency leaves every total computed against the old one until a provider
 * refreshes them - which never happens for an account without a provider.
 */
function wallos_rebase_currency_rates($db, $userId, $newMainCurrencyId)
{
    $statement = $db->prepare('SELECT rate FROM currencies WHERE id = :id AND user_id = :userId');
    $statement->bindValue(':id', $newMainCurrencyId, SQLITE3_INTEGER);
    $statement->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $row = $statement->execute()->fetchArray(SQLITE3_ASSOC);
    $base = $row ? (float) $row['rate'] : 0.0;

    if ($base <= 0) {
        return;
    }

    $update = $db->prepare('UPDATE currencies SET rate = CASE WHEN id = :id THEN 1.0 ELSE rate / :base END WHERE user_id = :userId');
    $update->bindValue(':id', $newMainCurrencyId, SQLITE3_INTEGER);
    $update->bindValue(':base', $base, SQLITE3_FLOAT);
    $update->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $update->execute();
}

/**
 * Converts a price from the given currency into the user's main currency.
 *
 * An unknown currency or a missing rate leaves the price untouched, which is
 * what the per-row lookups did when they found no row.
 *
 * @param float|int|string $price
 * @param int              $currencyId
 * @param SQLite3          $db
 * @param int|null         $userId
 * @return float
 */
function wallos_convert_price($price, $currencyId, $db, $userId = null)
{
    $rates = wallos_currency_rates($db, $userId);
    $rate = $rates[(int) $currencyId] ?? null;

    if (empty($rate)) {
        return (float) $price;
    }

    return (float) $price / $rate;
}

/**
 * Whether there is a real rate for a currency other than the main one. A new
 * currency starts at 1, which without a rate provider is a placeholder.
 */
function hasExchangeRate($currencyId, $db, $userId)
{
    $rate = (float) (wallos_currency_rates($db, $userId)[(int) $currencyId] ?? 0);
    if ($rate <= 0) {
        return false;
    }

    return $rate != 1.0
        || (bool) $db->querySingle('SELECT COUNT(*) FROM fixer WHERE user_id = ' . (int) $userId);
}
