import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import Button from '../../../Components/Button';
import AuthLayout from '../../../Layouts/AuthLayout';

// Where an emailed sign-in link lands (PortalAuthController::confirm). The
// link signs in only once this button is pressed: mail scanners open every
// link in an email first, and mustn't use it up.
export default function ConfirmSignIn({ action }) {
    const [processing, setProcessing] = useState(false);

    function submit(e) {
        e.preventDefault();
        setProcessing(true);
        router.post(action, {}, { onFinish: () => setProcessing(false) });
    }

    return (
        <AuthLayout title="Client Hub" subtitle="Sign in to follow your project">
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
