// Who an invoice or proposal goes to: the client's contacts as toggles,
// any number of them (HasRecipients on the server). `value` is the ids in
// the order picked -- the first is who the email greets, so the chips say
// the order. None picked, it goes to `defaultLabel` (the billing contacts,
// or the primary contact). A contact with no email shows, but can't be
// picked: there'd be nowhere to send it.
export default function ContactPicker({ contacts = [], value = [], onChange, defaultLabel, disabled = false, emptyLabel = 'Select a client first' }) {
    const ids = value.map(Number);

    function toggle(id) {
        onChange(ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id]);
    }

    if (disabled) {
        return <div className="contact-picker contact-picker--empty form-hint">{emptyLabel}</div>;
    }
    if (contacts.length === 0) {
        return <div className="contact-picker contact-picker--empty form-hint">This client has no contacts yet.</div>;
    }

    const first = contacts.find((c) => c.id === ids[0]);

    return (
        <div className="contact-picker">
            <div className="contact-picker__chips" role="group" aria-label="Send to">
                {contacts.map((contact) => {
                    const order = ids.indexOf(contact.id);
                    const on = order !== -1;
                    return (
                        <label
                            key={contact.id}
                            title={contact.email || 'No email address'}
                            className={`recipient-chip${on ? ' recipient-chip--selected' : ''}${contact.email ? '' : ' contact-picker__chip--no-email'}`}
                        >
                            <input type="checkbox" checked={on} disabled={!contact.email && !on} onChange={() => toggle(contact.id)} hidden />
                            {on && ids.length > 1 && <span className="contact-picker__order">{order + 1}</span>}
                            {contact.name}
                            {!contact.email && <span className="recipient-chip__sublabel">no email</span>}
                        </label>
                    );
                })}
            </div>
            <p className="form-hint form-hint--attached">
                {ids.length === 0
                    ? `No one picked: it goes to ${defaultLabel}.`
                    : `Goes to ${ids.length === 1 ? first?.name : `${ids.length} people`}${ids.length > 1 && first ? `; the email greets ${first.name.split(' ')[0]}` : ''}.`}
            </p>
        </div>
    );
}
