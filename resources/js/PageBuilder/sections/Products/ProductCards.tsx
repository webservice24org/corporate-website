import { useId, useState, type CSSProperties } from "react";
import { ArrowRight, ArrowUpRight, Package } from "lucide-react";
import type { SectionSettings } from "../../types";
import {
    getContainerClass, getCustomClass, getHorizontalPadding, getSectionId,
    getSectionSpacing, getVisibilityClass,
} from "../../utils/sectionStyles";
import { previewRequest, useCatalog } from "./catalog";
import "./products.css";

type Props = { settings: SectionSettings; preview?: boolean; libraryPreview?: boolean };
type Card = {
    name: string; category?: string; brand?: string; image?: string;
    description?: string; price?: string; url?: string;
};

// These illustrations appear only in the library. The section settings contain no sample product data.
const samples = [
    { name: "Matte Seal", category: "Surface care", brand: "Forma", ink: "#086b60", tint: "#d9eee7" },
    { name: "Beeswax", category: "Finishes", brand: "Forma", ink: "#a95020", tint: "#fae8d2" },
    { name: "Aqua Coat", category: "Additives", brand: "Forma", ink: "#304f88", tint: "#dee7f7" },
    { name: "Wood Oil", category: "Protection", brand: "Forma", ink: "#6b4e8c", tint: "#ebe1f2" },
];

function Illustration({ item, index }: { item: typeof samples[number]; index: number }) {
    const id = "pc-" + useId().replace(/:/g, "");
    const low = index % 2 === 1;
    return <svg viewBox="0 0 240 180" width="100%" height="100%" aria-hidden="true">
        <defs>
            <linearGradient id={id}>
                <stop stopColor="#bcc8ca" /><stop offset=".2" stopColor="white" />
                <stop offset=".65" stopColor="#f8faf8" /><stop offset="1" stopColor="#b3bdbe" />
            </linearGradient>
        </defs>
        <ellipse cx="124" cy="155" rx="68" ry="8" fill={item.ink} opacity=".13" />
        <g transform={low ? "translate(-28 32) scale(1.23 .79)" : undefined}>
            <rect x="75" y="40" width="90" height="114" rx="12" fill={"url(#" + id + ")"} />
            <rect x="73" y="31" width="94" height="17" rx="5" fill={item.ink} />
            <rect x="73" y="32" width="94" height="5" rx="3" fill="white" opacity=".25" />
            <path d="M75 66Q120 71 165 66V133Q120 139 75 133Z" fill={item.ink} />
            <path d="M75 109L117 83L165 117V133Q120 139 75 133Z" fill="white" opacity=".12" />
            <path d="M75 120L121 98L165 127V133Q120 139 75 133Z" fill="white" opacity=".14" />
            <circle cx="120" cy="83" r="6" fill={item.tint} />
            <text x="120" y="106" textAnchor="middle" fill="white" fontSize="11" fontWeight="700">{item.name}</text>
            <path d="M106 117H134" stroke="white" strokeWidth="2" opacity=".8" />
        </g>
    </svg>;
}

function ProductImage({ item, fit }: { item: Card; fit: string }) {
    const [failed, setFailed] = useState("");
    return item.image && failed !== item.image
        ? <img alt={item.name} src={item.image} loading="lazy" decoding="async"
            onError={() => setFailed(item.image ?? "")} style={{ objectFit: fit === "cover" ? "cover" : "contain" }} />
        : <Package aria-hidden="true" size={38} strokeWidth={1.3} style={{ opacity: .5 }} />;
}

function link(value: unknown) {
    const url = String(value ?? "").trim();
    return /^(?:\/(?!\/)|#[\w-]|https?:\/\/[^/\s])[^\s\\]*$/i.test(url) && !url.includes("\\") ? url : "";
}

function size(value: unknown, fallback: number, min: number, max: number) {
    return Math.max(min, Math.min(max, Number.isFinite(Number(value)) ? Number(value) : fallback));
}

const ratios: Record<string, string> = { square: "1", wide: "16 / 9", landscape: "4 / 3", portrait: "3 / 4" };

function Cards({ settings: s, preview, libraryPreview, list }: Props & { list: boolean }) {
    const request = preview && !libraryPreview ? previewRequest(s) : null;
    const result = useCatalog<Card>(request, 200);
    const items: Card[] = libraryPreview ? samples.slice(0, list ? 4 : 3)
        : preview ? result.items : Array.isArray(s.cards) ? s.cards : [];
    if (!items.length) {
        if (!preview) return null;
        return <div className="m-5 rounded-xl border border-dashed bg-slate-50 px-5 py-10 text-center text-sm text-slate-600" role="status">
            <Package className="mx-auto mb-3 size-7 text-slate-400" />
            {s.restricted ? "Inventory access required for this company." :
                result.loading ? "Loading products…" : result.error ?? (request
                    ? "No active products match. This section stays hidden until there is a match."
                    : "Choose a company and products in Content to preview this section.")}
            {result.error && <button type="button" className="ml-2 underline" onClick={result.reload}>Retry</button>}
        </div>;
    }

    const href = s.show_button ? link(s.button_url) : "";
    const background = s.background_type === "image" && link(s.background_image);
    const align = s.text_alignment === "right" ? "right" : s.text_alignment === "center" ? "center" : "left";
    const style = {
        ...getSectionSpacing(s),
        paddingInline: getHorizontalPadding(s),
        backgroundColor: String(s.background_color ?? "#ffffff"),
        backgroundImage: background ? "url(" + JSON.stringify(background) + ")" : undefined,
        backgroundSize: "cover", backgroundPosition: "center",
        textAlign: align, color: String(s.text_color),
        "--pc-columns": size(s.columns, 3, 1, 6),
        "--pc-tablet": size(s.tablet_columns, 2, 1, 4),
        "--pc-mobile": size(s.mobile_columns, 1, 1, 2),
        "--pc-gap": size(s.gap, 22, 0, 100) + "px",
        "--pc-radius": size(s.radius, 16, 0, 100) + "px",
        "--pc-pad": size(s.card_padding, 20, 0, 80) + "px",
        "--pc-title": size(s.title_font_size, 38, 12, 120) + "px",
        "--pc-text": size(s.text_font_size, 16, 10, 42) + "px",
        "--pc-name": size(s.name_size, 21, 10, 56) + "px",
        "--pc-accent": String(s.accent_color), "--pc-border": String(s.border_color),
        "--pc-card": String(s.card_color), "--pc-image": String(s.image_color),
        "--pc-ratio": ratios[String(s.image_ratio)] ?? "4 / 3",
        "--pc-shadow": s.shadow ? "0 8px 24px -14px rgb(15 23 42 / .23)" : "none",
    } as CSSProperties;

    return <section id={preview ? undefined : getSectionId(s) || undefined}
        className={["pb-products", list ? "pb-products--list" : "", preview ? "" : getVisibilityClass(s), getCustomClass(s)].join(" ")}
        style={style}>
        <div className={"mx-auto " + getContainerClass(s)}>
            {(s.eyebrow || s.title || s.subtitle) ? <header>
                {s.eyebrow ? <div className="pc-overline">{String(s.eyebrow)}</div> : null}
                {s.title ? <h2 style={{ color: String(s.title_color) }}>{String(s.title)}</h2> : null}
                {s.subtitle ? <p>{String(s.subtitle)}</p> : null}
            </header> : null}
            <div className="pc-grid">
                {items.map((item, index) => (
                    <article key={item.url ?? index} className="pc-card">
                        {s.show_image ? <div className="pc-media" style={{ backgroundColor: libraryPreview ? samples[index].tint : undefined }}>
                            {libraryPreview ? <Illustration item={samples[index]} index={index} />
                                : <ProductImage item={item} fit={String(s.image_fit)} />}
                        </div> : null}
                        <div className="pc-copy">
                            {s.show_category && item.category ? <div className="pc-category">{item.category}</div> : null}
                            <h3 style={{ color: String(s.name_color) }}>{item.name}</h3>
                            {s.show_brand && item.brand ? <div className="pc-brand">{item.brand}</div> : null}
                            {s.show_description && item.description ? <p>{item.description}</p> : null}
                            {s.show_price && item.price ? <strong style={{ color: String(s.price_color) }}>{item.price}</strong> : null}
                            <div className="pc-link">
                                {preview || !item.url ? (
                                    <span>View details <ArrowRight size={16} aria-hidden="true" /></span>
                                ) : (
                                    <a className="pc-detail" href={item.url} aria-label={"View details for " + item.name}>
                                        View details <ArrowRight size={16} aria-hidden="true" />
                                    </a>
                                )}
                                {href && s.button_label ? (
                                    <a className="pc-enquiry" href={preview ? undefined : href}
                                        aria-label={String(s.button_label) + " — " + item.name}>
                                        {String(s.button_label)} <ArrowUpRight size={16} aria-hidden="true" />
                                    </a>
                                ) : null}
                            </div>
                        </div>
                    </article>
                ))}
            </div>
        </div>
    </section>;
}

export function ProductGrid(props: Props) { return <Cards {...props} list={false} />; }
export function ProductList(props: Props) { return <Cards {...props} list />; }
