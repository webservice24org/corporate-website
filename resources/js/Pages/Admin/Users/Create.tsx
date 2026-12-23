import AdminLayout from "@/Layouts/admin-layout";

import {
    Head,
    Link,
    useForm,
} from "@inertiajs/react";

import {
    ArrowLeft,
    Save,
} from "lucide-react";

import {
    Button,
} from "@/Components/ui/button";

import UserForm, {
    type UserFormData,
} from "@/Components/Admin/UserForm";

type Role = {
    id: number;
    name: string;
};

type Partner = { id: number; type: string; name: string; email: string | null; phone: string | null; address: string | null; company_id: number };
type CreateData = UserFormData & { account_type: string; partner_id: string };

type Props = {
    canCreatePartner: boolean;
    partners: Partner[];
    roles: Role[];
};

export default function Create({
    roles, canCreatePartner, partners,
}: Props) {
    const {
        data,
        setData,
        post,
        processing,
        errors,
    } = useForm<CreateData>({
        account_type: "standard",
        partner_id: "",
        name: "",
        email: "",

        password: "",
        password_confirmation:
            "",

        roles: [],

        profile_photo: null,

        remove_profile_photo:
            false,

        phone: "",
        employee_id: "",

        designation: "",
        department: "",

        date_of_birth: "",
        gender: "",

        address: "",
        city: "",
        country: "",

        bio: "",
    });

    const submit = () => {
        post(
            "/admin/users",
            {
                forceFormData:
                    true,
            },
        );
    };

    return (
        <AdminLayout>
            <Head title="Create User" />

            <div className="space-y-6">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-2xl font-bold">
                            Create User
                        </h1>

                        <p className="mt-1 text-sm text-muted-foreground">
                            Create a user,
                            complete their
                            profile and assign
                            access roles.
                        </p>
                    </div>

                    <div className="flex gap-2">
                        <Link
                            href="/admin/users"
                            className="inline-flex h-9 items-center gap-2 rounded-md border bg-background px-4 text-sm font-medium hover:bg-muted"
                        >
                            <ArrowLeft className="size-4" />
                            Back
                        </Link>

                        <Button
                            onPress={
                                submit
                            }
                            isDisabled={
                                processing
                            }
                        >
                            <Save />

                            {processing
                                ? "Saving..."
                                : "Create User"}
                        </Button>
                    </div>
                </div>

                {canCreatePartner && <div className="rounded-xl border bg-background p-5 space-y-4">
                    <h2 className="font-semibold">Account type</h2>
                    <select className="w-full rounded-md border bg-background p-2" value={data.account_type} onChange={e => setData({...data, account_type: e.target.value, partner_id: "", roles: []})}>
                        <option value="standard">Standard user</option><option value="depot">Approved Depot</option><option value="dealer">Approved Dealer</option>
                    </select>
                    {data.account_type !== "standard" && <>
                        <label className="block text-sm font-medium">Select approved business</label>
                        <select className="w-full rounded-md border bg-background p-2" value={data.partner_id} onChange={e => {
                            const partner = partners.find(p => p.type === data.account_type && String(p.id) === e.target.value);
                            setData({...data, partner_id: e.target.value, name: partner?.name ?? "", email: partner?.email ?? "", phone: partner?.phone ?? "", address: partner?.address ?? "", roles: []});
                        }}><option value="">Select business</option>{partners.filter(p => p.type === data.account_type).map(p => <option key={p.id} value={p.id}>{p.name} — #{p.id} (Company #{p.company_id})</option>)}</select>
                        <p className="text-sm text-muted-foreground">The buyer role and business link are assigned automatically. Businesses with an assigned user are excluded.</p>
                        {errors.partner_id && <p className="text-sm text-red-600">{errors.partner_id}</p>}
                    </>}
                </div>}
                <UserForm
                    data={
                        data
                    }
                    setData={
                        setData
                    }
                    errors={
                        errors
                    }
                    roles={
                        data.account_type === "standard" ? roles : []
                    }
                />
            </div>
        </AdminLayout>
    );
}