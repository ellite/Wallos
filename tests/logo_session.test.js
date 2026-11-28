const { test } = require('node:test');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

for (const endpoint of ['search.php', 'icon_search.php', 'google_search.php']) {
  test(`${endpoint} releases the authenticated session before remote work`, () => {
    const source = fs.readFileSync(path.join(__dirname, '../endpoints/logos', endpoint), 'utf8');
    // Run the endpoint's actual authentication preamble, stopping at the first
    // remote-work declaration. Only the database connection is replaced.
    const boundary = endpoint === 'icon_search.php' ? 'const ICON_SEARCH_CACHE_TTL' :
      endpoint === 'search.php' ? "if (isset($_GET['search']))" : "if (!isset($_GET['search'])";
    const preamble = source.slice(0, source.indexOf(boundary))
      .replace(/require_once[^;]+;/g, '')
      .replace('<?php', '');
    const run = spawnSync('php', ['-r', `session_start(); $_SESSION['loggedin'] = true; ${preamble}
      echo session_status() === PHP_SESSION_ACTIVE ? 'locked' : 'released';`], { encoding: 'utf8' });
    assert.equal(run.status, 0, run.stderr);
    assert.equal(run.stdout, 'released');
  });
}
