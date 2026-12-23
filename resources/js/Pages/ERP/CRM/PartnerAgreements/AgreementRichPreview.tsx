import { createElement } from 'react';
import type { CSSProperties, ReactNode } from 'react';
import './agreement-wording.css';

const tags = new Set('p div br strong b em i u s strike sub sup ul ol li blockquote hr a span code pre h1 h2 h3 h4 h5 h6'.split(' '));
const dropped = new Set('script style iframe svg math img object embed template form input video audio link meta base'.split(' '));
const styles: Record<string, keyof CSSProperties> = {
    'text-align':'textAlign', 'font-family':'fontFamily', 'font-size':'fontSize',
    'color':'color', 'background-color':'backgroundColor', 'font-weight':'fontWeight',
    'font-style':'fontStyle', 'text-decoration':'textDecoration', 'margin-left':'marginLeft',
    'padding-left':'paddingLeft', 'text-indent':'textIndent',
};

export default function AgreementRichPreview({html, expand, saved=false}: {html:string; expand:(value:string)=>string; saved?:boolean}) {
    if (typeof document === 'undefined') return null;
    const template = document.createElement('template');
    template.innerHTML = html;
    const visit = (node:Node,key:string,depth:number):ReactNode => {
        if (depth>60) return null;
        if (node.nodeType===3) return expand(node.textContent??'');
        if (node.nodeType!==1) return null;
        const element=node as HTMLElement;
        const tag=element.tagName.toLowerCase();
        if (dropped.has(tag)) return null;
        if (depth===0 && (tag==='p'||tag==='div') &&
            (element.textContent?.trim()==='[[PAGE_BREAK]]'||(saved&&element.className==='agreement-page-break'))) {
            return <div key={key} className="agreement-page-break" aria-label="Page break"/>;
        }
        const children=Array.from(element.childNodes).map((child,i)=>visit(child,key+'.'+i,depth+1));
        if (!tags.has(tag)) return children;
        const style:CSSProperties={};
        for (const [css,prop] of Object.entries(styles)) {
            const value=element.style.getPropertyValue(css).trim();
            // No functions (other than RGB colors), URL references, or layout overrides.
            if (value && (/^[a-zA-Z0-9#.,% "'+-]{1,100}$/.test(value)||/^rgba?\([0-9.,% ]{1,45}\)$/.test(value))) {
                (style as Record<string,string>)[prop]=value;
            }
        }
        const props={key,style,...(tag==='ol'&&/^[1-9]\d{0,5}$/.test(element.getAttribute('start')??'')?{start:Number(element.getAttribute('start'))}:{})};
        // Non-interactive preview: never use pasted URLs, arbitrary attributes or raw HTML.
        return tag==='br'||tag==='hr'?createElement(tag,props):createElement(tag,props,...children);
    };
    return <div className="agreement-rich-wording">{Array.from(template.content.childNodes).map((node,i)=>visit(node,String(i),0))}</div>;
}
