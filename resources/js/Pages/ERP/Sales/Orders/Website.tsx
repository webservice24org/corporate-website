import { Head, Link, router, usePage } from "@inertiajs/react";
import ERPLayout from "@/Layouts/erp-layout";
import { useAuthorization } from "@/hooks/useAuthorization";
import { button, input, type Company } from "./types";

type LinkedDocument = { id: number; number: string; status: string };
type WebsiteOrder = {
    quotation: LinkedDocument | null; sales_order: LinkedDocument | null; has_posted_delivery: boolean; invoices: LinkedDocument[];
    id: number; reference: string; company_id: number; buyer_name: string; buyer_type: string; buyer_email: string;
    dealer_id: number | null; depot_id: number | null; placed: string; status: string; sales_quotation_id: number | null;
    product_name: string; variant_name: string | null; quantity: string; unit_name: string; subtotal: string;
    recipient: string; phone: string; address: string; upazila_name: string; district_name: string; division_name: string;
    notes: string | null;
};
type Props = {
    companies: Pick<Company, "id" | "name">[];
    filters: {company_id?: string; search?: string; status?: string};
    orders: { data: WebsiteOrder[]; prev_page_url: string | null; next_page_url: string | null };
};
const status: Record<string, string> = { pending: "Pending review", reviewing: "Under review", quotation: "Quotation linked", declined: "Declined" };
const url = "/erp/sales/website-orders";

export default function Website({ companies, filters, orders }: Props) {
    const { can } = useAuthorization();
    const { errors } = usePage().props;
    const prepare = can("erp.sales-quotations.create") && can("erp.sales-quotations.view") && can("erp.sales-customers.select");
    return <ERPLayout><Head title="Website orders" /><div className="space-y-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <div><h1 className="text-2xl font-semibold">Website orders</h1>
                <p className="mt-1 text-sm text-slate-600">Review incoming orders and follow their quotation, confirmed sales order, delivery and invoice.</p></div>
            <div className="flex gap-2"><Link href="/erp/sales/orders" className={button}>Sales orders</Link>{can("erp.sales-invoices.view") && <Link href="/erp/sales/invoices" className={button}>Invoices</Link>}</div>
        </div>
        <form key={JSON.stringify(filters)} className="grid items-end gap-3 rounded-xl border bg-white p-4 md:grid-cols-4"
            onSubmit={e => {
                e.preventDefault();
                router.get(url, Object.fromEntries(new FormData(e.currentTarget).entries()), { preserveScroll: true });
            }}>
            <label className="text-sm">Company<select className={input} name="company_id" defaultValue={filters.company_id ?? ""}>
                <option value="">All companies</option>{companies.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select></label>
            <label className="text-sm">Reference<input className={input} name="search" defaultValue={filters.search ?? ""} maxLength={80} /></label>
            <label className="text-sm">Status<select className={input} name="status" defaultValue={filters.status ?? ""}>
                <option value="">All statuses</option>{Object.entries(status).map(([key, text]) => <option key={key} value={key}>{text}</option>)}
            </select></label>
            <button className={button}>Apply filters</button>
        </form>
        {Object.entries(errors ?? {}).map(([key, message]) => <p role="alert" key={key} className="text-sm text-red-700">{String(message)}</p>)}
        {orders.data.length === 0 && <p className="rounded-xl border bg-white p-8 text-center text-slate-600">No website orders found.</p>}
        {orders.data.map(row => <article className="space-y-4 rounded-xl border bg-white p-5 text-sm [overflow-wrap:anywhere]" key={row.id}>
            <div className="flex flex-wrap items-center justify-between gap-2 border-b pb-3">
                <div><strong>{row.reference}</strong> · {companies.find(c => Number(c.id) === Number(row.company_id))?.name}
                    <p className="text-slate-500">{row.placed} (Dhaka)</p></div>
                <strong>{status[row.status]}</strong>
            </div>
            <div className="grid gap-4 md:grid-cols-3">
                <div><p className="capitalize text-slate-500">{row.buyer_type.replace("-", " ")}</p><strong>{row.buyer_name}</strong>
                    <p>{row.buyer_email}</p>
                    {row.depot_id && <p>Depot #{row.depot_id}{row.dealer_id && " · Dealer #" + row.dealer_id}</p>}
                </div>
                <div><p className="text-slate-500">Product</p>
                    <strong>{row.product_name}{row.variant_name && " · " + row.variant_name}</strong>
                    <p>{row.quantity} {row.unit_name} · {row.subtotal}</p>
                </div>
                <div><p className="text-slate-500">Delivery</p>
                    <strong>{row.recipient} · {row.phone}</strong>
                    <p>{row.address}, {row.upazila_name}, {row.district_name}, {row.division_name}</p>
                    {row.notes && <p className="mt-2 whitespace-pre-wrap text-slate-600">{row.notes}</p>}
                </div>
            </div>
            <div className="rounded-lg border bg-slate-50 p-3">
                <h3 className="font-semibold">Order to invoice</h3>
                <div className="mt-2 grid gap-3 sm:grid-cols-3">
                    <div><p className="text-slate-500">Quotation</p>{row.quotation ? <Link className="font-medium text-indigo-700" href={"/erp/sales/quotations/" + row.quotation.id}>{row.quotation.number} · {row.quotation.status.replace(/_/g, " ")}</Link> : <span>{row.sales_quotation_id ? "Linked" : "Not created"}</span>}</div>
                    <div><p className="text-slate-500">Sales order</p>{row.sales_order ? <Link className="font-medium text-indigo-700" href={"/erp/sales/orders/" + row.sales_order.id}>{row.sales_order.number} · {row.sales_order.status.replace(/_/g, " ")}</Link> : <span>Not created</span>}</div>
                    {can("erp.sales-invoices.view") && <div><p className="text-slate-500">Invoices</p>{row.invoices.length ? row.invoices.map(invoice => <p key={invoice.id}><Link className="font-medium text-indigo-700" href={"/erp/sales/invoices/" + invoice.id}>{invoice.number} · {invoice.status}</Link></p>) : <span>Not created</span>}</div>}
                </div>
                {["pending", "reviewing"].includes(row.status) && <p className="mt-3 text-slate-600">Next: prepare the quotation for the correct CRM customer. A website order is not yet a billable sales invoice.</p>}
                {row.quotation && !row.sales_order && <p className="mt-3 text-slate-600">{row.quotation.status === "accepted" ? "Next: create the sales order." : "Next: complete the quotation workflow and record acceptance."}</p>}
                {row.sales_order && can("erp.sales-deliveries.view") && !row.has_posted_delivery && <p className="mt-3 text-slate-600">Next: confirm the sales order, reserve stock where required, and post actual fulfillment before invoicing.</p>}
                {row.has_posted_delivery && <p className="mt-3 text-slate-600">Posted fulfillment is available. Prepare an invoice for unbilled quantities, or open an existing invoice.</p>}
            </div>
            <div className="flex flex-wrap gap-2">
                {row.quotation?.status === "accepted" && !row.sales_order && can("erp.sales-orders.create") && <Link className={button} href={`/erp/sales/orders/create?company_id=${row.company_id}&sales_quotation_id=${row.quotation.id}`}>Create sales order</Link>}
                {row.sales_order && can("erp.sales-orders.view") && <Link className={button} href={`/erp/sales/orders/${row.sales_order.id}`}>Open sales order</Link>}
                {row.sales_order && can("erp.sales-deliveries.view") && <Link className={button} href={`/erp/sales/deliveries?sales_order_id=${row.sales_order.id}`}>Delivery notes</Link>}
                {row.sales_order && ["confirmed", "partially_delivered"].includes(row.sales_order.status) && can("erp.sales-deliveries.view") && can("erp.sales-deliveries.create") && <Link className={button} href={`/erp/sales/deliveries/create?company_id=${row.company_id}&sales_order_id=${row.sales_order.id}`}>Prepare delivery</Link>}
                {row.sales_order && row.has_posted_delivery && can("erp.sales-invoices.view") && can("erp.sales-invoices.create") && can("erp.sales-deliveries.view") && <Link className={button} href={`/erp/sales/invoices/create?company_id=${row.company_id}&sales_order_id=${row.sales_order.id}`}>Prepare invoice</Link>}
                {row.status === "pending" && can("erp.sales-orders.edit") &&
                    <button className={button} onClick={() => router.patch(url + "/" + row.id, { status: "reviewing" }, { preserveScroll: true })}>Start review</button>}
                {["pending", "reviewing"].includes(row.status) && <>
                    {prepare && <Link className={button} href={"/erp/sales/quotations/create?website_order=" + row.id}>Prepare quotation</Link>}
                    {can("erp.sales-orders.reject") && <button className={button} onClick={() => {
                        if (window.confirm("Decline website order " + row.reference + "?")) {
                            router.patch(url + "/" + row.id, { status: "declined" }, { preserveScroll: true });
                        }
                    }}>Decline</button>}
                </>}
                {row.sales_quotation_id && can("erp.sales-quotations.view") &&
                    <Link className={button} href={"/erp/sales/quotations/" + row.sales_quotation_id}>View quotation</Link>}
            </div>
        </article>)}
        <div className="flex gap-3">
            {orders.prev_page_url && <Link className={button} href={orders.prev_page_url}>Previous</Link>}
            {orders.next_page_url && <Link className={button} href={orders.next_page_url}>Next</Link>}
        </div>
    </div></ERPLayout>;
}
