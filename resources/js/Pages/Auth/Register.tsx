import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import GuestLayout from '@/Layouts/GuestLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import { FormEventHandler, useState } from 'react';

export default function Register() {
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
    });

    const [showPassword, setShowPassword] = useState(false);
    const rules = [
        {label: 'At least 8 characters', pass: data.password.length >= 8},
        {label: 'Uppercase letter (A–Z)', pass: /[A-Z]/.test(data.password)},
        {label: 'Lowercase letter (a–z)', pass: /[a-z]/.test(data.password)},
        {label: 'Number (0–9)', pass: /[0-9]/.test(data.password)},
        {label: 'Special character (!@#$)', pass: /[^A-Za-z0-9\s]/.test(data.password)},
    ];
    const strength = rules.filter(rule => rule.pass).length;
    const valid = strength === rules.length && data.password === data.password_confirmation;
    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        if (!valid) return;
        post(route('register'), {
            onFinish: () => reset('password', 'password_confirmation'),
        });
    };

    return (
        <GuestLayout>
            <Head title="Create a customer account" />
            <h1 className="mb-2 text-2xl font-semibold text-slate-900">Create a customer account</h1>
            <p className="mb-5 text-sm text-slate-600">
                You’ll register as a general customer. If you have a depot or dealer account, use your company-issued login.
            </p>

            <form onSubmit={submit}>
                <div>
                    <InputLabel htmlFor="name" value="Name" />

                    <TextInput
                        id="name"
                        name="name"
                        value={data.name}
                        className="mt-1 block w-full"
                        autoComplete="name"
                        isFocused={true}
                        onChange={(e) => setData('name', e.target.value)}
                        required
                    />

                    <InputError message={errors.name} className="mt-2" />
                </div>

                <div className="mt-4">
                    <InputLabel htmlFor="email" value="Email" />

                    <TextInput
                        id="email"
                        type="email"
                        name="email"
                        value={data.email}
                        className="mt-1 block w-full"
                        autoComplete="username"
                        onChange={(e) => setData('email', e.target.value)}
                        required
                    />

                    <InputError message={errors.email} className="mt-2" />
                </div>

                <div className="mt-4">
                    <InputLabel htmlFor="password" value="Password" />

                    <TextInput
                        id="password"
                        type={showPassword ? "text" : "password"}
                        name="password"
                        value={data.password}
                        className="mt-1 block w-full"
                        autoComplete="new-password"
                        onChange={(e) => setData('password', e.target.value)}
                        required
                    />

                    <button type="button" className="mt-2 text-sm font-semibold text-teal-700" onClick={() => setShowPassword(!showPassword)}>{showPassword ? 'Hide passwords' : 'Show passwords'}</button>
                    <div className="mt-3 h-2 overflow-hidden rounded-full bg-slate-200"><div className={`h-full transition-all ${strength === 5 ? 'bg-emerald-500' : 'bg-amber-500'}`} style={{width: `${strength * 20}%`}} /></div>
                    <ul className="mt-2 grid gap-1 text-xs sm:grid-cols-2" aria-live="polite">{rules.map(rule => <li key={rule.label} className={rule.pass ? 'text-emerald-700' : 'text-slate-500'}>{rule.pass ? '✓' : '○'} {rule.label}</li>)}</ul>
                    <InputError message={errors.password} className="mt-2" />
                </div>

                <div className="mt-4">
                    <InputLabel
                        htmlFor="password_confirmation"
                        value="Confirm Password"
                    />

                    <TextInput
                        id="password_confirmation"
                        type={showPassword ? "text" : "password"}
                        name="password_confirmation"
                        value={data.password_confirmation}
                        className="mt-1 block w-full"
                        autoComplete="new-password"
                        onChange={(e) =>
                            setData('password_confirmation', e.target.value)
                        }
                        required
                    />

                    <InputError
                        message={errors.password_confirmation}
                        className="mt-2"
                    />
                </div>

                <div className="mt-4 flex items-center justify-end">
                    <Link
                        href={route('login')}
                        className="rounded-md text-sm text-gray-600 underline hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                    >
                        Already registered?
                    </Link>

                    <PrimaryButton className="ms-4" disabled={processing || !valid}>
                        Register
                    </PrimaryButton>
                </div>
            </form>
        </GuestLayout>
    );
}
