import { usePage } from '@inertiajs/react';

export default function GuestLayout({ children }) {
    const { app } = usePage().props;
    return (
        <div className="flex min-h-screen">
            <div className="relative hidden w-1/2 flex-col justify-between overflow-hidden bg-brand-800 p-10 text-white lg:flex">
                <div className="absolute -right-24 -top-24 h-96 w-96 rounded-full bg-brand-700/60" />
                <div className="absolute -bottom-32 -left-16 h-96 w-96 rounded-full bg-brand-900/60" />
                <div className="relative flex items-center gap-3">
                    <img src={app.logo || '/images/kasu-logo.png'} className="h-14 w-auto rounded-xl bg-white object-contain p-1.5" alt="" />
                    <div><div className="text-lg font-bold">{app.university}</div><div className="text-sm text-brand-200">{app.institute}</div></div>
                </div>
                <div className="relative">
                    <h1 className="text-3xl font-bold leading-tight">Affiliated colleges<br />result processing</h1>
                    <p className="mt-3 max-w-md text-brand-100">Register students, enter semester scores, calculate GPA and CGPA, and print signed result sheets — for every college affiliated to the Institute.</p>
                    <div className="mt-6 h-1 w-20 rounded bg-gold-500" />
                </div>
                <div className="relative text-xs text-brand-300">© {new Date().getFullYear()} {app.university}</div>
            </div>
            <div className="flex flex-1 items-center justify-center bg-gray-50 p-6">
                <div className="w-full max-w-md">
                    <div className="mb-6 flex items-center gap-3 lg:hidden">
                        <img src={app.logo || '/images/kasu-logo.png'} className="h-12 w-auto object-contain" alt="" />
                        <div><div className="font-bold text-gray-900">{app.university}</div><div className="text-sm text-gray-500">{app.institute}</div></div>
                    </div>
                    <div className="card p-8">{children}</div>
                </div>
            </div>
        </div>
    );
}
