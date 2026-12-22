import AppLayout from '@/Layouts/AppLayout';
import { Head } from '@inertiajs/react';
import { PageHeader } from '@/Components/UI';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';
import TwoFactorCard from './Partials/TwoFactorCard';
import SessionsCard from './Partials/SessionsCard';

export default function Edit({ mustVerifyEmail, status, twoFactor, sessions }) {
    return (
        <AppLayout title="My account">
            <Head title="My account" />
            <PageHeader title="My account" subtitle="Your name, email, password, two-step login and signed-in devices." />
            <div className="grid gap-4 xl:grid-cols-2">
                <div className="card p-6"><UpdateProfileInformationForm mustVerifyEmail={mustVerifyEmail} status={status} className="max-w-xl" /></div>
                <div className="card p-6"><UpdatePasswordForm className="max-w-xl" /></div>
                <div className="card p-6"><TwoFactorCard twoFactor={twoFactor} /></div>
                <div className="card p-6"><SessionsCard sessions={sessions} /></div>
            </div>
        </AppLayout>
    );
}
