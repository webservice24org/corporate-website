import { router } from "@inertiajs/react";
import { useRef, useState, type CSSProperties, type KeyboardEvent } from "react";
import {
    ArrowLeft, ArrowRight, ArrowUpRight, Check, ChevronLeft, ChevronRight,
    Copy, Maximize2, Package, ShoppingCart, X,
} from "lucide-react";
import "./product-details.css";
import RichContent from "@/Components/Editor/RichContent";

type ProductLink = {
    name: string;
    url: string;
    image?: string;
    category?: string | null;
    brand?: string | null;
    price?: string;
    description?: string;
};

export type ProductDetailsProps = {
    product: ProductLink & { images: string[]; body?: string; body_html?: string; summary_html?: string };
    collection: { title: string; href: string; accent: string };
    action: { label: string; href: string } | null;
    related: ProductLink[];
    orderUrl: string;
    signedIn: boolean;
};

function Gallery({ product }: Pick<ProductDetailsProps, "product">) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [selected, setSelected] = useState("");
    const [failed, setFailed] = useState<string[]>([]);
    const images = product.images.filter(image => !failed.includes(image));
    const index = Math.max(0, images.indexOf(selected));
    const src = images[index];
    const multiple = images.length > 1;
    const alt = product.name + (multiple ? " — image " + (index + 1) + " of " + images.length : "");
    function move(amount: number) {
        if (images.length) setSelected(images[(index + amount + images.length) % images.length]);
    }
    function keyDown(event: KeyboardEvent<HTMLElement>) {
        if (!multiple || !["ArrowLeft", "ArrowRight"].includes(event.key)) return;
        event.preventDefault();
        move(event.key === "ArrowRight" ? 1 : -1);
    }
    function remove(path: string) {
        if (images.length === 1 && dialog.current?.open) dialog.current.close();
        setFailed(current => current.includes(path) ? current : [...current, path]);
    }
    const controls = multiple ? <>
        <button className="pd-step pd-prev" type="button" aria-label="Previous image" onClick={() => move(-1)}>
            <ChevronLeft size={20} />
        </button>
        <button className="pd-step pd-next" type="button" aria-label="Next image" onClick={() => move(1)}>
            <ChevronRight size={20} />
        </button>
        <span className="pd-count" aria-live="polite">{index + 1} / {images.length}</span>
    </> : null;

    return (
        <div className="pd-gallery" role="group" aria-label="Product photos" onKeyDown={keyDown}>
            <div className="pd-stage">
                {src ? (
                    <button type="button" className="pd-open" aria-label={"Enlarge " + alt}
                        onClick={() => dialog.current?.showModal()}>
                        <img src={src} alt={alt} onError={() => remove(src)} />
                        <span className="pd-expand"><Maximize2 size={17} /></span>
                    </button>
                ) : (
                    <div className="pd-placeholder"><Package size={60} strokeWidth={1.2} />Image unavailable</div>
                )}
                {controls}
            </div>
            {multiple && <div className="pd-thumbs">
                {images.map((image, i) => (
                    <button key={image} type="button" aria-label={"Show image " + (i + 1)}
                        aria-pressed={image === src} onClick={() => setSelected(image)}>
                        <img src={image} alt="" loading="lazy" onError={() => remove(image)} />
                    </button>
                ))}
            </div>}
            <dialog ref={dialog} className="pd-dialog" aria-label={product.name + " photos"}>
                {src && <img src={src} alt={alt} onError={() => remove(src)} />}
                <button type="button" className="pd-close" aria-label="Close enlarged image" onClick={() => dialog.current?.close()}>
                    <X size={20} />
                </button>
                {controls}
            </dialog>
        </div>
    );
}

function CopyLink() {
    const [state, setState] = useState<"idle" | "copied" | "manual">("idle");
    async function copy() {
        try {
            await navigator.clipboard.writeText(window.location.href);
            setState("copied");
        } catch {
            setState("manual");
        }
    }
    return <div className="pd-copy">
        <button className="pd-secondary" type="button" onClick={copy}>
            {state === "copied" ? <Check size={16} /> : <Copy size={16} />}
            <span aria-live="polite">{state === "copied" ? "Link copied" : "Copy link"}</span>
        </button>
        {state === "manual" && <input aria-label="Select and copy product URL" readOnly autoFocus
            onFocus={event => event.currentTarget.select()} value={window.location.href} />}
    </div>;
}

function RelatedProduct({ item }: { item: ProductLink }) {
    const [failed, setFailed] = useState(false);
    return <a className="pd-related-card" href={item.url}>
        <span className="pd-mini">
            {item.image && !failed ? <img src={item.image} alt="" loading="lazy" onError={() => setFailed(true)} />
                : <Package size={28} strokeWidth={1.3} />}
        </span>
        <span className="pd-related-copy">
            {item.category && <small>{item.category}</small>}
            <strong>{item.name}</strong>
            {item.price && <span>{item.price}</span>}
        </span>
        <ArrowRight size={18} aria-hidden="true" />
    </a>;
}

export default function ProductDetailsView({ product, collection, action, related, orderUrl, signedIn }: ProductDetailsProps) {
    const accent = /^#[0-9a-f]{6}$/i.test(collection.accent) ? collection.accent : "#087662";
    const label = product.category && product.category.toLowerCase() !== product.name.toLowerCase()
        ? product.category : "Product details";
    return (
        <div className="pd-page" style={{ "--pd-accent": accent } as CSSProperties}>
            <nav className="pd-trail" aria-label="Breadcrumb">
                <a href="/">Home</a>
                <ChevronRight size={14} aria-hidden="true" />
                <a href={collection.href}>{collection.title}</a>
                <ChevronRight size={14} aria-hidden="true" />
                <span aria-current="page">{product.name}</span>
            </nav>
            <article className="pd-product">
                <Gallery product={product} />
                <div className="pd-info">
                    <div className="pd-kicker">{label}</div>
                    <h1>{product.name}</h1>
                    {product.brand && <p className="pd-brand">Brand <strong>{product.brand}</strong></p>}
                    {product.price && <div><p className="pd-price">{product.price}</p><p className="text-xs text-slate-500">Customer price. Your account price is calculated at checkout.</p></div>}
                    {(product.summary_html?.trim() || product.description?.trim()) && (
                        product.summary_html !== undefined
                            ? <RichContent html={product.summary_html} className="pd-summary" />
                            : <p className="pd-summary">{product.description}</p>
                    )}
                    <div className="pd-purchase">
                        <div className="pd-actions">
                            <button type="button" className="pd-cart" onClick={() => router.post(orderUrl.replace("/order/", "/basket/"), {}, { preserveScroll: true })}>
                                <ShoppingCart size={19} aria-hidden="true" />
                                Add to cart
                            </button>
                            <button type="button" className="pd-primary" onClick={() => router.post(orderUrl.replace("/order/", "/basket/"), { checkout: true })}>Order now</button>
                            {action && <a href={action.href} className="pd-primary">
                                {action.label}<ArrowUpRight size={18} aria-hidden="true" />
                            </a>}
                        </div>
                        <p className="pd-cart-note">{signedIn
                            ? <a href="/account/orders">My orders</a>
                            : <>Sign in to order. New customers can register on the login page.</>}</p>
                    </div>
                    <div className="pd-utilities">
                        <a href={collection.href} className="pd-back">
                            <ArrowLeft size={16} aria-hidden="true" /> Back to {collection.title}
                        </a>
                        <CopyLink />
                    </div>
                </div>
                {(product.body_html?.trim() || product.body?.trim()) && (
                    <section className="pd-description" aria-label="Product description">
                        <h2>Product description</h2>
                        {product.body_html !== undefined ? <RichContent html={product.body_html} /> : <p>{product.body}</p>}
                    </section>
                )}
            </article>
            {related.length > 0 && <section className="pd-related" aria-label="More products">
                <h2>More from {collection.title}</h2>
                <div>{related.map(item => <RelatedProduct item={item} key={item.url} />)}</div>
            </section>}
        </div>
    );
}
