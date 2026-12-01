# scripts/dev — boundary checks

Each `*-check.php` runs against a real WordPress with the Taxonomy Modeller and this module active
(`php scripts/dev/<name>-check.php [path/to/wordpress]`); most build their own small structure (`lib/struktur.php`) inside
the modeller's no-write bracket.

- **Seed first:** on a fresh local test WordPress, run `php scripts/dev/seed-stock.php` once before the checks and before
  other modules' seeds (manufacturing), outside any no-write bracket. It creates the stock model from
  `seed/stock-model.json`, writes the ids into the option `taxmod_stock_structure` and shares label and project through the
  modeller's roles; it refuses any site that is not localhost/127.0.0.1, and a second run writes nothing (`seed-twice-check.php`).
- Never on the live site.
