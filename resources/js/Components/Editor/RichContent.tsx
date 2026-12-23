import './rich-content.css';

/** HTML is sanitized by ProductDescription on the server, never raw user input. */
export default function RichContent({ html, className = '' }: { html: string; className?: string }) {
    return <div className={'corporate-rich-content ' + className} dangerouslySetInnerHTML={{ __html: html }} />;
}
