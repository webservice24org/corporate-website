import { Head } from "@inertiajs/react";
import FrontendLayout from "@/Layouts/frontend-layout";
import ProductDetailsView, { type ProductDetailsProps } from "@/Components/Frontend/ProductDetailsView";

export default function ProductDetails(props: ProductDetailsProps) {
    const { product } = props;
    const summary = (product.description || product.body || "").replace(/\s+/g, " ").trim();
    return (
        <FrontendLayout>
            <Head title={product.name}>
                {summary && <meta name="description" content={summary.slice(0, 160)} />}
                <link rel="canonical" href={product.url} />
            </Head>
            <ProductDetailsView key={product.url} {...props} />
        </FrontendLayout>
    );
}
