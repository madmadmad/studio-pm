// A project's tags (Brand, Website...), each its color dot and name. Tags
// are for finding projects; they don't touch the books (that's an
// invoice's category).

const tagStyle = (tag) => ({ '--tag-color': tag.color });

// The tags as a row of chips; nothing when there are none.
export function TagChips({ tags = [] }) {
    if (!tags.length) return null;
    return (
        <span className="tag-list">
            {tags.map((tag) => (
                <span key={tag.id} className="tag-chip" style={tagStyle(tag)}>
                    <span className="tag-chip__dot" aria-hidden="true" />
                    {tag.name}
                </span>
            ))}
        </span>
    );
}

// Every tag as a toggle, the chosen ones (`value`, tag ids) tinted.
export function TagPicker({ tags, value, onChange }) {
    function toggle(id) {
        onChange(value.includes(id) ? value.filter((v) => v !== id) : [...value, id]);
    }

    return (
        <div className="tag-list" role="group" aria-label="Tags">
            {tags.map((tag) => {
                const on = value.includes(tag.id);
                return (
                    <button
                        key={tag.id}
                        type="button"
                        onClick={() => toggle(tag.id)}
                        aria-pressed={on}
                        className={`tag-chip tag-chip--toggle${on ? ' tag-chip--on' : ''}`}
                        style={tagStyle(tag)}
                    >
                        <span className="tag-chip__dot" aria-hidden="true" />
                        {tag.name}
                    </button>
                );
            })}
        </div>
    );
}
