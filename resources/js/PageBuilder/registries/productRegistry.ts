import type { SectionField, SectionGroup } from "../types";
import { advancedFields, alignmentFields, backgroundFields, typographyFields } from "../fields";
import { ProductGrid, ProductList } from "../sections/Products/ProductCards";
import { emptySource } from "../sections/Products/catalog";

function columns(key: string, label: string, max: number): SectionField {
    return {
        key, label, type: "select", group: "style", panel: "layout",
        options: Array.from({ length: max }, (_, i) => ({ label: String(i + 1), value: String(i + 1) })),
    };
}

const fields: SectionField[] = [
    { key: "source", label: "Products", type: "product-source" },
    { key: "eyebrow", label: "Overline", type: "text", maxLength: 60 },
    { key: "title", label: "Heading", type: "text", maxLength: 150 },
    { key: "subtitle", label: "Introduction", type: "textarea", maxLength: 400, rows: 2 },
    { key: "show_image", label: "Show featured image", type: "checkbox" },
    { key: "show_category", label: "Show category", type: "checkbox" },
    { key: "show_brand", label: "Show brand", type: "checkbox" },
    { key: "show_description", label: "Show short description on cards", type: "checkbox" },
    { key: "show_price", label: "Publish selling price", type: "checkbox" },
    { key: "show_detail_summary", label: "Show short description beside product image", type: "checkbox" },
    { key: "show_full_description", label: "Show full description below product gallery", type: "checkbox" },
    { key: "show_gallery", label: "Publish gallery on details page", type: "checkbox" },
    { key: "show_button", label: "Add a separate enquiry or custom link", type: "checkbox" },
    { key: "button_label", label: "Link label", type: "text", maxLength: 60, visibleWhen: { field: "show_button", equals: true } },
    { key: "button_url", label: "Shared link URL", type: "url", placeholder: "/contact or #enquiry", visibleWhen: { field: "show_button", equals: true } },
    columns("columns", "Desktop columns", 6),
    columns("tablet_columns", "Tablet columns", 4),
    columns("mobile_columns", "Mobile columns", 2),
    { key: "gap", label: "Gap (px)", group: "style", panel: "layout", type: "number" },
    { key: "card_color", label: "Card background", group: "style", panel: "cards", type: "color" },
    { key: "border_color", label: "Border color", group: "style", panel: "cards", type: "color" },
    { key: "image_color", label: "Image background", group: "style", panel: "cards", type: "color" },
    { key: "image_fit", label: "Image fit", group: "style", panel: "cards", type: "select", options: [
        { label: "Contain", value: "contain" }, { label: "Cover", value: "cover" },
    ] },
    { key: "image_ratio", label: "Image shape", group: "style", panel: "cards", type: "select", options: [
        { label: "Landscape (4:3)", value: "landscape" }, { label: "Square", value: "square" },
        { label: "Wide (16:9)", value: "wide" }, { label: "Portrait (3:4)", value: "portrait" },
    ] },
    { key: "card_padding", label: "Card padding (px)", group: "style", panel: "cards", type: "number" },
    { key: "radius", label: "Corner radius (px)", group: "style", panel: "cards", type: "number" },
    { key: "shadow", label: "Soft shadow", group: "style", panel: "cards", type: "checkbox" },
    { key: "name_size", label: "Product name size (px)", group: "style", panel: "cards", type: "number" },
    { key: "name_color", label: "Product name", group: "style", panel: "cards", type: "color" },
    { key: "price_color", label: "Selling price", group: "style", panel: "cards", type: "color" },
    ...typographyFields, ...alignmentFields, ...backgroundFields, ...advancedFields,
];

const defaults = {
    source: emptySource, eyebrow: "Product catalog", title: "Featured products", subtitle: "",
    show_image: true, show_category: true, show_brand: false, show_description: false,
    show_detail_summary: true, show_full_description: true, show_gallery: true,
    show_price: false, show_button: false, button_label: "Enquire now", button_url: "",
    background_type: "color", background_color: "#ffffff", background_image: "",
    title_font_size: 38, text_font_size: 16, title_color: "#112337", text_color: "#536376",
    accent_color: "#087662", text_alignment: "left", card_color: "#ffffff", image_color: "#f1f5f5",
    name_color: "#112337", price_color: "#087662", border_color: "#e1e8eb",
    columns: "3", tablet_columns: "2", mobile_columns: "1", gap: 22,
    radius: 16, card_padding: 20, name_size: 21, image_fit: "contain", image_ratio: "landscape", shadow: true,
    margin_top: 0, margin_bottom: 0, padding_top: 52, padding_bottom: 52, padding_horizontal: 24,
    container_width: "xl", hide_mobile: false, hide_tablet: false, hide_desktop: false,
    custom_class: "", section_id: "",
};

export const productRegistry: SectionGroup = {
    type: "products", label: "Products",
    designs: [
        {
            id: "products-grid", label: "Product Grid", component: ProductGrid,
            description: "Showcase ERP products by category, ID or title in responsive cards.",
            defaultSettings: defaults, fields,
        },
        {
            id: "products-list", label: "Product List", component: ProductList,
            description: "Compact product cards with side images for a longer inventory selection.",
            defaultSettings: {
                ...defaults, title: "Our products", eyebrow: "Explore the range",
                columns: "2", tablet_columns: "1", image_ratio: "square", name_size: 19, show_brand: true,
                background_color: "#f5f7fb", image_color: "#eef1f8", accent_color: "#3548a5",
                card_padding: 16, gap: 16, radius: 12, shadow: false,
            }, fields,
        },
    ],
};
