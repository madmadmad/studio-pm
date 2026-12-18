import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import Button from '../../Components/Button';
import AuthLayout from '../../Layouts/AuthLayout';

// Where a client update's Unsubscribe link lands
// (ClientUpdateUnsubscribeController). Nothing changes until the button is
// pressed: mail scanners open every link in an email first.
export default function UpdatesUnsubscribe({ action, email, done }) {
    const [processing, setProcessing] = useState(false);

    function submit(e) {
        e.preventDefault();
        setProcessing(true);
        router.post(action, {}, { preserveScroll: true, onFinish: () => setProcessing(false) });
    }

    return (
        <AuthLayout logo>
            <Head title="Unsubscribe" />
            {done ? (
                <div className="card auth-shell__card">
                    <p className="auth-shell__text">You’re unsubscribed{email ? ` (${email})` : ''}. You won’t get any more server updates from us by email.</p>
                    <p className="auth-shell__text">Changed your mind? Just reply to any of our emails.</p>
                </div>
            ) : (
                <form onSubmit={submit} className="card auth-shell__card">
                    <p className="auth-shell__text">Stop getting emails about your website’s server: updates, vulnerabilities and patches{email ? ` (to ${email})` : ''}?</p>
                    <Button type="submit" disabled={processing} autoFocus className="btn--lg auth-shell__submit">
                        Unsubscribe
                    </Button>
                </form>
            )}
        </AuthLayout>
    );
}
