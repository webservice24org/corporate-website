import { useEffect, useState } from "react";
import axios from "axios";
import type { SectionSettings } from "../../types";

export type Option = { id: number; name: string };
export type ProductSource = {
    company: number | null;
    mode: "category" | "manual" | "title";
    categories: number[];
    ids: number[];
    title: string;
    sort: "newest" | "az" | "za";
    limit: number;
};

export const emptySource: ProductSource = {
    company: null, mode: "category", categories: [], ids: [], title: "", sort: "newest", limit: 6,
};

export function sourceFrom(value: unknown): ProductSource {
    const s = { ...emptySource, ...(value as Partial<ProductSource>) };
    return { ...s, title: s.title ?? "", ids: s.ids ?? [], categories: s.categories ?? [] };
}

export function previewRequest(settings: SectionSettings) {
    const source = sourceFrom(settings.source);
    if (!source.company || settings.restricted) return null;
    if (source.mode === "manual" && !source.ids.length) return null;
    if (source.mode === "category" && !source.categories.length) return null;
    if (source.mode === "title" && !source.title.trim()) return null;
    const { show_category, show_brand, show_description, show_image, show_price } = settings;
    return {
        action: "preview", company: source.company,
        settings: { source, show_category, show_brand, show_description, show_image, show_price },
    };
}

type Result<T> = { key: string; items: T[]; more?: boolean; error?: string };

// Use the same scoped endpoint for the picker and the live preview.
// Changing colors or spacing does not cause another inventory request.
export function useCatalog<T>(request: object | null, delay = 150) {
    const key = request ? JSON.stringify(request) : "";
    const [result, setResult] = useState<Result<T>>({ key: "", items: [] });
    const [retry, setRetry] = useState(0);
    useEffect(() => {
        if (!key) return;
        const abort = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const { data } = await axios.post<{ items: T[]; more?: boolean }>(
                    "/admin/page-builder/products", JSON.parse(key),
                    { signal: abort.signal, headers: { Accept: "application/json" } },
                );
                if (!Array.isArray(data?.items)) throw new Error("Unexpected catalog response");
                if (!abort.signal.aborted) setResult({ key, items: data.items, more: data.more });
            } catch (error) {
                if (abort.signal.aborted) return;
                const status = axios.isAxiosError(error) ? error.response?.status : null;
                setResult({ key, items: [], error: status === 403
                    ? "You do not have access to these products."
                    : status === 422 ? "Check your product selection."
                    : "Could not load products. Check your session and try again." });
            }
        }, delay);
        return () => { window.clearTimeout(timer); abort.abort(); };
    }, [key, delay, retry]);

    const current = key && result.key === key ? result : undefined;
    return {
        items: current?.items ?? [],
        loading: Boolean(key && !current),
        error: current?.error,
        more: current?.more,
        reload: () => { setResult({ key: "", items: [] }); setRetry(v => v + 1); },
    };
}
