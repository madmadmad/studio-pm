# Pulling data out of Bonsai for the import

Bonsai's CSV exports cover expenses and invoices, but not invoice line items,
project statuses or tags. Those come from Bonsai's own API, read from a
signed-in Chrome tab: app.hellobonsai.com sits behind Cloudflare, so scripts
can't call it directly. Paste each snippet into DevTools → Console on any
Bonsai page. Each one saves a JSON file to Downloads.

Put everything in `~/Downloads/bonsai-cutover/`. Then run, in order:
`bonsai:import`, `bonsai:proposals` and `bonsai:projects` (see each command's
`--help`).

## Invoices with line items → `items.jsonl`

```js
(async () => {
  const get = async (u) => { const r = await fetch(u, { headers: { Accept: 'application/json' } }); if (!r.ok) throw new Error(u + ' → ' + r.status); return r.json(); };
  const rowsOf = (j) => Array.isArray(j) ? j : (j.invoices || j.data || j.records || []);
  const all = []; let page = 1, total = 1;
  do {
    const j = await get(`/api/v1/invoices?page=${page}&json_root=false&limit=30`);
    all.push(...rowsOf(j)); total = j.total_pages || j.meta?.total_pages || 1;
  } while (++page <= total);
  const out = [];
  for (const row of all) {
    const inv = row.invoice || row;
    const d = await get(`/api/v1/invoices/${inv.id}`); out.push(d.invoice || d);
  }
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([JSON.stringify(out)], { type: 'application/json' }));
  a.download = 'bonsai-invoices.json'; a.click();
})();
```

Then convert the file. Keep the expense lines: the importer matches them to
the billable expenses.

```sh
python3 -I docs/bonsai/invoices_to_items.py ~/Downloads/bonsai-invoices.json ~/Downloads/bonsai-cutover/items.jsonl --with-expense-lines
```

On 2026-11-28 this matched the connector-made `items.jsonl` line for line on
all 687 invoices both had.

## Projects, archived ones included → `bonsai-projects.json`

Bonsai's Projects page asks for `status=not_archived`. The `registry_filters`
"status is all" condition returns everything. `status=all` on its own returns
a 500.

```js
(async () => {
  const f = btoa(JSON.stringify({ op: 'and', conditions: [{ field: 'status', operator: 'is', value: 'all' }] })).replace(/=+$/, '');
  const all = []; let page = 1, total = 1;
  do {
    const j = await (await fetch(`/api/v1/projects?json_root=false&limit=30&page=${page}&registry_filters=${f}`, { headers: { Accept: 'application/json' } })).json();
    all.push(...(Array.isArray(j) ? j : (j.projects || j.data || j.records || []))); total = j.total_pages || 1;
  } while (++page <= total);
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([JSON.stringify(all)], { type: 'application/json' }));
  a.download = 'bonsai-projects.json'; a.click();
})();
```

## Catching up after launch: `bonsai:import --catch-up`

Run this regularly until every invoice collected in Bonsai is paid. Pull
fresh `expenses.csv`, `invoices.csv` and `items.jsonl` (bank and card exports
are optional), then dry-run with the usual options plus `--catch-up`, read the
report, and add `--force`.

On top of a normal import, which adds new invoices and expenses, it:

- records the payment on an invoice Bonsai now shows as paid but that's open
  here (same method and fee as the import), and turns off "Collecting in
  Bonsai"
- lists an open invoice Bonsai no longer has, or whose total changed
- recognizes an expense edited in Bonsai (two of date, name and amount still
  match a row that's gone) and doesn't import it again. If only its project or
  client changed, it's just linked; otherwise it's listed to update by hand.
- lists an expense gone from Bonsai, to delete here if it was deleted there

Nothing is ever deleted or edited automatically.

### Invoice payments only (since Dec 4, 2026)

Card charges now come from Plaid, and the team enters everything else here,
so a catch-up leaves out `--expenses`: it records the payments Bonsai takes on
its remaining open invoices (the fee comes from the invoice export) and
doesn't touch expenses. Only a fresh `invoices.csv` is needed, plus the last
`items.jsonl`:

```sh
php artisan bonsai:import --catch-up --invoices=invoices.csv --items=items.jsonl
```

Keep exporting Bonsai's expenses and the Capital One CSV each week anyway,
saved but not imported, as history in case the bank feed fails or Plaid
limits the account. Falling back to a full catch-up with `--expenses` would
import every Bonsai expense not already here, including ones entered here by
hand since, so check its dry run for copies before forcing it.
