import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import Button from '../../Components/Button';
import AuthLayout from '../../Layouts/AuthLayout';

// Where the accountant's emailed sign-in link lands
// (AccountantSignInController::confirm). It signs in only once this button
// is pressed: mail scanners open every link in an email first, and mustn't
// use it up.
export default function ConfirmLinkSignIn({ action }) {
    const [processing, setProcessing] = useState(false);

    function submit(e) {
        e.preventDefault();
        setProcessing(true);
        router.post(action, {}, { onFinish: () => setProcessing(false) });
    }

    return (
        <AuthLayout logo>
            <Head title="Sign in" />
            <form onSubmit={submit} className="card auth-shell__card">
                <p className="auth-shell__text">Your sign-in link is ready.</p>
                <Button type="submit" disabled={processing} autoFocus className="btn--lg auth-shell__submit">
                    Sign in
                </Button>
            </form>
        </AuthLayout>
    );
}
