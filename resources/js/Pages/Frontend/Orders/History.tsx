import { Head, Link } from "@inertiajs/react";
import { ArrowLeft, ArrowRight, Package } from "lucide-react";
import FrontendLayout from "@/Layouts/frontend-layout";
import "./orders.css";

type Receipt = {
    reference: string; status: string; buyer_type: string; buyer_name: string; placed: string;
    product_name: string; variant_name: string | null; quantity: string; unit_name: string; subtotal: string | null;
    recipient: string; phone: string; address: string; upazila_name: string; district_name: string; division_name: string; notes: string | null;
};
type Props = { order?: Receipt; orders?: { data: Receipt[]; prev_page_url: string | null; next_page_url: string | null } };
const status: Record<string, string> = {
    pending: "Pending review", reviewing: "Under review", quotation: "Quotation in progress", declined: "Declined",
    sent: "Quotation sent", accepted: "Quotation accepted", expired: "Quotation expired", confirmed: "Confirmed",
    partially_delivered: "Partially delivered", delivered: "Delivered", closed: "Closed", cancelled: "Cancelled",
};

function Summary({ order: row, detail }: {order: Receipt; detail?: boolean}) {
    return <article className="wo-card">
        <div className="wo-line"><strong>{row.reference}</strong><span className="wo-badge">{status[row.status] ?? row.status}</span></div>
        <div><h2>{row.product_name}{row.variant_name && " · " + row.variant_name}</h2>
            <p>{row.quantity} {row.unit_name} · {row.placed} (Dhaka)</p></div>
        <div className="wo-line"><span>Estimated subtotal</span><strong>{row.subtotal ?? "To be confirmed"}</strong></div>
        {detail ? <>
            <div className="wo-total"><span>{row.buyer_type.replace("-", " ")}</span><strong>{row.buyer_name}</strong></div>
            <div><h3>Deliver to {row.recipient}</h3><p>{row.phone}</p>
                <p>{row.address}, {row.upazila_name}, {row.district_name}, {row.division_name}</p></div>
            {row.notes && <div><h3>Delivery notes</h3><p>{row.notes}</p></div>}
            {row.status === "pending" && <p className="wo-hint">Your order has been received. Keep your reference for the sales team.</p>}
        </> : <Link href={"/account/orders/" + row.reference}>View order <ArrowRight size={16} /></Link>}
    </article>;
}

export default function History({ order, orders }: Props) {
    const title = order ? "Order details" : "My orders";
    return <FrontendLayout><Head title={title} /><div className="wo"><div className="wo-wrap wo-history">
        <nav><a href="/account/dashboard">My dashboard</a> <Link href={order ? "/account/orders" : "/"}><ArrowLeft size={16} /> {order ? "My orders" : "Home"}</Link>
            <span><Link href="/">Browse products</Link><Link href="/logout" method="post" as="button">Log out</Link></span></nav>
        <h1>{title}</h1>
        {order && <Summary order={order} detail />}
        {orders?.data.map(row => <Summary key={row.reference} order={row} />)}
        {orders?.data.length === 0 && <section className="wo-card">
            <h2><Package size={22} /> No orders yet</h2>
            <p>Choose a product and select Order now to get started.</p>
            <Link href="/">Browse products <ArrowRight size={16} /></Link>
        </section>}
        {orders && <nav>
            {orders.prev_page_url && <Link href={orders.prev_page_url}>Previous</Link>}
            {orders.next_page_url && <Link href={orders.next_page_url}>Next</Link>}
        </nav>}
    </div></div></FrontendLayout>;
}
