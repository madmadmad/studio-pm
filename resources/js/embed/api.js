// The review API on studio-pm (routes/embed.php), wherever this script was
// served from. The token is the access; no cookies are ever sent.
export function createApi(base, token) {
    async function request(method, path, body) {
        const response = await fetch(`${base}/review-api/${path}`, {
            method,
            mode: 'cors',
            credentials: 'omit',
            headers: {
                Accept: 'application/json',
                'X-Review-Token': token,
                ...(body ? { 'Content-Type': 'application/json' } : {}),
            },
            body: body ? JSON.stringify(body) : undefined,
        });

        let data = null;
        try {
            data = await response.json();
        } catch {
            data = null;
        }

        if (!response.ok) {
            const error = new Error(firstError(data) || 'Something went wrong. Try again.');
            error.status = response.status;
            error.closed = Boolean(data?.closed);
            throw error;
        }

        return data;
    }

    return {
        review: () => request('GET', 'review'),
        comments: (url) => request('GET', `comments?url=${encodeURIComponent(url)}`),
        createComment: (payload) => request('POST', 'comments', payload),
        reply: (id, payload) => request('POST', `comments/${id}/replies`, payload),
        setStatus: (id, status, authorName) => request('PATCH', `comments/${id}`, { status, author_name: authorName || null }),
    };
}

function firstError(data) {
    if (!data) return null;
    if (data.errors) {
        const first = Object.values(data.errors)[0];
        if (Array.isArray(first) && first.length) return first[0];
    }
    return data.message || null;
}
