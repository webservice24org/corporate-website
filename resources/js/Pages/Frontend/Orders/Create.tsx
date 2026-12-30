import { Head, Link, useForm } from "@inertiajs/react";
import { ArrowLeft, ArrowRight, MapPin, Package, ShoppingBag } from "lucide-react";
import type { PropsWithChildren } from "react";
import FrontendLayout from "@/Layouts/frontend-layout";
import "./orders.css";

type Choice = { id: number; name: string };
type Item = { name: string; url: string; image: string | null; company: string; currency: string; price: string | null };
type Checkout = {
    problem: null;
    item: Item;
    submissionId: string;
    orderUrl: string;
    accounts: { key: string; type: string; name: string }[];
    contact: { name: string; phone: string };
    unit: Choice & { short: string; places: number };
    accountPrices: Record<string, string | null>;
    variants: (Choice & { prices: Record<string, string | null> })[];
    divisions: Choice[];
    districts: (Choice & { division_id: number })[];
    upazilas: (Choice & { district_id: number })[];
};

function Field({ label, error, children }: PropsWithChildren<{label: string; error?: string}>) {
    return <label className="wo-field">
        <span>{label}</span>{children}
        {error && <small role="alert">{error}</small>}
    </label>;
}

function choices(rows: Choice[]) {
    return rows.map(row => <option key={row.id} value={row.id}>{row.name}</option>);
}

// Use the same half-up rounding as ERP Sales. Never submit this calculated amount.
export function subtotal(price: string, quantity: string): string | null {
    if (!/^[0-9]{1,5}(?:\.[0-9]{1,4})?$/.test(quantity) || Number(quantity) <= 0 || Number(quantity) > 10000) return null;
    const [whole, fraction = ""] = quantity.split(".");
    const units = BigInt(whole + fraction.padEnd(4, "0"));
    const cents = (BigInt(price.replace(".", "")) * units + 5000n) / 10000n;
    return (cents / 100n).toLocaleString("en-US") + "." + String(cents % 100n).padStart(2, "0");
}

function OrderForm({ item, submissionId, orderUrl, accounts, contact, unit, variants, accountPrices, divisions, districts, upazilas }: Checkout) {
    const form = useForm({
        submission_id: submissionId, account: accounts.length === 1 ? accounts[0].key : "",
        variant_id: "", unit_id: "", quantity: "", displayed_price: null as string | null,
        recipient: contact.name, phone: contact.phone, division_id: "", district_id: "", upazila_id: "", address: "", notes: "",
    });
    const { data, setData, errors, processing } = form;
    const account = accounts.find(option => option.key === data.account);
    const variant = variants.find(row => row.id === Number(data.variant_id));
    const price = account ? (variants.length ? variant?.prices[account.key] ?? null : accountPrices[account.key] ?? null) : null;
    const rate = price === null ? null : item.currency + " " + price;
    const amount = price === null ? null : subtotal(price, data.quantity);
    const localDistricts = districts.filter(row => Number(row.division_id) === Number(data.division_id));
    const localUpazilas = upazilas.filter(row => Number(row.district_id) === Number(data.district_id));
    const step = unit.places ? "0." + "0".repeat(unit.places - 1) + "1" : "1";
    const label = (type: string) => type === "general-customer" ? "General customer" : type === "depot" ? "Depot" : "Dealer";

    return <form className="wo-grid" onSubmit={event => {
        event.preventDefault();
        if (processing) return;
        form.transform(values => ({ ...values, displayed_price: rate }));
        form.post(orderUrl, { preserveScroll: true });
    }}>
        <section className="wo-card wo-product">
            <h2><ShoppingBag size={20} /> Order details</h2>
            <div className="wo-item">
                <div className="wo-image">{item.image ? <img src={item.image} alt="" /> : <Package size={32} />}</div>
                <div><p>{item.company}</p><h3>{item.name}</h3>
                    {rate && <p>{rate} per {unit.short}</p>}
                </div>
            </div>
            {accounts.length > 1
                ? <Field label="Order for" error={errors.account}>
                    <select required value={data.account} onChange={e => setData("account", e.target.value)}>
                        <option value="">Select your business</option>
                        {accounts.map(a => <option key={a.key} value={a.key}>{label(a.type)} · {a.name}</option>)}
                    </select>
                </Field>
                : account && <div className="wo-account"><span>{label(account.type)}</span><strong>{account.name}</strong></div>}
            {variants.length > 0 && <Field label="Variant" error={errors.variant_id}>
                <select required value={data.variant_id} onChange={e => setData("variant_id", e.target.value)}>
                    <option value="">Select variant</option>{choices(variants)}
                </select>
            </Field>}
            <div className="wo-pair">
                <Field label="Unit" error={errors.unit_id}>
                    <select name="unit_id" required value={data.unit_id} onChange={e => setData("unit_id", e.target.value)}>
                        <option value="">Select unit</option><option value={unit.id}>{unit.name} ({unit.short})</option>
                    </select>
                </Field>
                <Field label="Quantity" error={errors.quantity}>
                    <input name="quantity" required type="number" inputMode={unit.places ? "decimal" : "numeric"} min={step}
                        step={step} max="10000" placeholder="Enter quantity" value={data.quantity}
                        onChange={e => setData("quantity", e.target.value)} />
                </Field>
            </div>
            <div className="wo-total" aria-live="polite">
                <span>Estimated subtotal</span>
                <strong>{item.price === null ? "To be confirmed" : amount && data.unit_id ? item.currency + " " + amount : "—"}</strong>
            </div>
            <p className="wo-hint">Price is based on your selected buyer account and variant. Sales will confirm availability and delivery. No payment is taken here.</p>
        </section>
        <section className="wo-card wo-delivery">
            <h2><MapPin size={20} /> Delivery address</h2>
            <div className="wo-pair">
                <Field label="Recipient name" error={errors.recipient}>
                    <input required autoComplete="name" maxLength={150} value={data.recipient} onChange={e => setData("recipient", e.target.value)} />
                </Field>
                <Field label="Phone" error={errors.phone}>
                    <input required type="tel" autoComplete="tel" placeholder="01XXXXXXXXX" maxLength={30}
                        value={data.phone} onChange={e => setData("phone", e.target.value)} />
                </Field>
            </div>
            <div className="wo-areas">
                <Field label="Division" error={errors.division_id}>
                    <select required name="division_id" value={data.division_id}
                        onChange={e => setData({ ...data, division_id: e.target.value, district_id: "", upazila_id: "" })}>
                        <option value="">Select division</option>{choices(divisions)}
                    </select>
                </Field>
                <Field label="District" error={errors.district_id}>
                    <select required name="district_id" disabled={!data.division_id} value={data.district_id}
                        onChange={e => setData({ ...data, district_id: e.target.value, upazila_id: "" })}>
                        <option value="">Select district</option>{choices(localDistricts)}
                    </select>
                </Field>
                <Field label="Upazila" error={errors.upazila_id}>
                    <select required name="upazila_id" disabled={!data.district_id} value={data.upazila_id}
                        onChange={e => setData("upazila_id", e.target.value)}>
                        <option value="">Select upazila</option>{choices(localUpazilas)}
                    </select>
                </Field>
            </div>
            {(!divisions.length || (data.division_id && !localDistricts.length) || (data.district_id && !localUpazilas.length)) &&
                <p role="alert">No active delivery areas are available here. Please check your selection or contact sales.</p>}
            <Field label="Street or village address" error={errors.address}>
                <textarea required autoComplete="street-address" maxLength={500} rows={2} placeholder="House, road, village or landmark"
                    value={data.address} onChange={e => setData("address", e.target.value)} />
            </Field>
            <Field label="Delivery notes (optional)" error={errors.notes}>
                <textarea rows={2} maxLength={1000} placeholder="Any instructions for the delivery team?"
                    value={data.notes} onChange={e => setData("notes", e.target.value)} />
            </Field>
            {Object.keys(errors).length > 0 && <p role="alert">{errors.displayed_price || errors.submission_id || Object.values(errors)[0]}</p>}
            <button className="wo-primary" type="submit" disabled={processing}>
                {processing ? "Placing order…" : "Place order"} <ArrowRight size={18} />
            </button>
        </section>
    </form>;
}

export default function Create(props: Checkout | {problem: string; item: Item}) {
    return <FrontendLayout><Head title="Place order" /><div className="wo"><div className="wo-wrap">
        <nav><Link href={props.item.url}><ArrowLeft size={16} /> Back to product</Link>
            <span><Link href="/basket">Basket</Link><Link href="/account/orders">My orders</Link><Link href="/logout" method="post" as="button">Log out</Link></span>
        </nav>
        <h1>Place your order</h1>
        {props.problem !== null
            ? <section className="wo-card"><h2>{props.item.name}</h2><p role="alert">{props.problem}</p></section>
            : <OrderForm key={props.orderUrl} {...props} />}
    </div></div></FrontendLayout>;
}
