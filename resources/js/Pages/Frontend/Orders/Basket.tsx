import { Head, Link, router } from '@inertiajs/react';
import FrontendLayout from '@/Layouts/frontend-layout';
import { ShoppingBag, Trash2 } from 'lucide-react';
import './orders.css';
type Item = { key: string; product: { name: string; url: string; image?: string; price?: string } | null; orderUrl: string };
export default function Basket({items}: {items: Item[]}) {
    return <FrontendLayout><Head title="Shopping basket"/><div className="wo"><div className="wo-wrap">
        <nav><Link href="/">Continue shopping</Link><Link href="/account/orders">My orders</Link></nav>
        <h1 className="flex items-center gap-3"><ShoppingBag/> Shopping basket ({items.length})</h1>
        <p className="mb-5">Select checkout for each product to choose its unit, quantity and delivery details. Your buyer-account price is calculated at checkout.</p>
        {!items.length && <section className="wo-card">Your basket is empty. <Link href="/">Browse products</Link></section>}
        {items.map(item => <section key={item.key} className="wo-card mb-4 flex flex-wrap items-center justify-between gap-4">
            <div className="wo-item">{item.product?.image && <img className="size-20 rounded object-contain" src={item.product.image} alt=""/>}<div>{item.product ? <><Link href={item.product.url}>{item.product.name}</Link>{item.product.price && <p>Customer price: {item.product.price}</p>}</> : 'Product no longer available'}</div></div>
            <div className="flex items-center gap-3">{item.product && <Link className="wo-primary" href={item.orderUrl}>Checkout</Link>}<button type="button" aria-label="Remove product" onClick={() => router.delete('/basket/'+item.key, {preserveScroll:true})}><Trash2 size={20}/></button></div>
        </section>)}
    </div></div></FrontendLayout>;
}
