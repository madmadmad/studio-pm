# Bonsai's /api/v1/invoices detail rows (bonsai-invoices.json) -> the importer's items.jsonl.
# Usage: python3 -I to_items.py bonsai-invoices.json items.jsonl [--with-expense-lines]
import json, sys
from decimal import Decimal
src, dst = sys.argv[1], sys.argv[2]
keep_expense = '--with-expense-lines' in sys.argv
def dec(v): return Decimal(str(v or 0))
out = []
for n in json.load(open(src)):
    items = [i for i in sorted(n['invoice_items'], key=lambda i: (i.get('position') or 0, i['id']))
             if keep_expense or not i.get('expense_id')]
    out.append({
        'bonsai_id': n['id'], 'invoice_number': n['invoice_number'], 'title': n['title'], 'status': n['status'],
        'issued_date': n['issued_date'], 'due_date': n['due_date'], 'sent_date': n['sent_date'],
        'company_id': int(n['project_data']['client_organization_id']) if (n.get('project_data') or {}).get('client_organization_id') else None,
        'project_id': n['project_id'], 'client_name': n['client_name'], 'client_email': n['client_email'],
        'subtotal': n['subtotal'], 'tax_amount': str(dec(n['total_amount']) - dec(n['subtotal']) + dec(n['discount_amount'])),
        'discount_amount': n['discount_amount'], 'total_amount': n['total_amount'],
        'kind': n['invoice_kind'], 'repeat_interval': n['auto_repeat_frequency'], 'series_id': None,
        'recurrence_active': bool(n['has_auto_repeat_schedule']),
        'items': [{'id': i['id'], 'name': i['name'], 'description': i['description'], 'quantity': i['amount'],
                   'rate': i['rate'], 'unit_type': i['unit_type'], 'total': i['total']} for i in items],
    })
out.sort(key=lambda r: r['issued_date'] or '', reverse=True)
with open(dst, 'w') as f:
    for r in out: f.write(json.dumps(r) + '\n')
print(len(out), 'invoices written')
