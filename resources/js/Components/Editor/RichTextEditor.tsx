import { useEffect, useRef } from 'react';
import axios from 'axios';
import { TiptapEditor } from '@webservice24org/laravel-tiptap-editor';
import '@webservice24org/laravel-tiptap-editor/editor.css';
import './rich-text-editor.css';

type Props = {
    value: string;
    onChange: (html: string) => void;
    uploadUrl?: string;
    toolbar?: 'full' | 'icons';
    minHeight?: number;
};

/**
 * The package exports the editor, not the toolbar. Find its top controls by
 * accessible labels, then tag their existing containers for scoped CSS.
 * No buttons are replaced or moved; the editor retains its React event
 * handlers, dialogs, and formatting controls.
 */
function compactToolbar(root: HTMLElement, iconsOnly = false) {
    const buttons = Array.from(root.querySelectorAll<HTMLElement>('button,[role="button"]'));
    const text = (node: HTMLElement) => [
        node.textContent?.trim(), node.getAttribute('aria-label'), node.getAttribute('title'),
    ].filter(Boolean).map(x => x!.replace(/\s+/g, ' ').toLowerCase());
    const button = (label: string) => buttons.find(node => text(node).some(x => x === label));
    const media = button('add media');
    const video = button('add video');
    const table = button('insert table');
    const news = button('news block');
    const visual = button('visual');
    // Non-submit controls in the editor must not accidentally publish the
    // enclosing product form. Leave explicitly typed/nested-dialog buttons alone.
    for (const item of buttons) {
        if (item.tagName === 'BUTTON' && !item.getAttribute('type')) {
            const ownForm = item.closest('form');
            if (!ownForm || !root.contains(ownForm)) item.setAttribute('type', 'button');
        }
    }

    if (!media || !visual) return;

    // Avoid accidentally interpreting the formatting toolbar's "Code" command
    // as the mode switch: Visual and Code must be in the same local toolbar.
    const common = (nodes: HTMLElement[]) => {
        let parent: HTMLElement | null = nodes[0].parentElement;
        while (parent && parent !== root) {
            if (nodes.every(node => parent!.contains(node))) return parent;
            parent = parent.parentElement;
        }
        return null;
    };
    const code = buttons.filter(node => text(node).some(x => x === 'code'))
        .map(node => ({ node, parent: common([visual, node]) }))
        .filter(x => x.parent && !x.parent.querySelector('[contenteditable="true"], .ProseMirror, textarea'))
        .sort((a, b) => Number(a.parent!.contains(media)) - Number(b.parent!.contains(media))
            || a.parent!.querySelectorAll('*').length - b.parent!.querySelectorAll('*').length)[0];
    if (!code?.parent) return;
    const modes = code.parent;
    const paragraph = Array.from(root.querySelectorAll<HTMLSelectElement>('select'))
        .find(node => Array.from(node.options).some(option => option.text.trim().toLowerCase() === 'paragraph'))
        ?? root.querySelector<HTMLElement>('[data-corporate-editor-heading]')
        ?? button('paragraph')
        ?? buttons.find(node => text(node).some(x => /^heading [1-6]$/.test(x)));
    paragraph?.setAttribute('data-corporate-editor-heading', '');
    const topButtons = [paragraph, media, video, table, news, visual, code.node].filter((x): x is HTMLElement => !!x);
    const top = common(topButtons);
    if (!top || top.querySelector('[contenteditable="true"], .ProseMirror, textarea')) return;

    // Short descriptions keep the original formatting icons. Hide the
    // upper toolbar (or only its controls if the package groups both rows).
    // Never hide a branch containing unrelated formatting controls.
    if (iconsOnly) {
        const hideTop = (node: HTMLElement) => {
            const contained = topButtons.filter(control => node.contains(control));
            if (!contained.length) return;
            const interactive = [
                ...Array.from(node.querySelectorAll<HTMLElement>('button,[role="button"]')),
                ...Array.from(node.querySelectorAll<HTMLSelectElement>('select')),
            ];
            if (topButtons.includes(node) || interactive.every(item =>
                contained.some(control => control.contains(item)))) {
                node.setAttribute('data-corporate-editor-icons-hidden', '');
                return;
            }
            for (const child of Array.from(node.children)) {
                if (child instanceof HTMLElement) hideTop(child);
            }
        };
        hideTop(top);
        return;
    }

    // Top controls may be direct children or separated into action/mode groups.
    // Keep every other toolbar row (e.g. formatting icons) on its own grid row.
    top.setAttribute('data-corporate-editor-top', '');
    const controls = topButtons;
    const branches = new Set<HTMLElement>();
    for (const control of controls) {
        control.setAttribute('data-corporate-editor-control', '');
        if (control.tagName === 'BUTTON' && !control.getAttribute('type')) {
            control.setAttribute('type', 'button');
        }
        let parent = control.parentElement;
        let branch = control;
        while (parent && parent !== top) {
            parent.setAttribute('data-corporate-editor-group', '');
            branch = parent;
            parent = parent.parentElement;
        }
        if (parent === top) branches.add(branch);
    }
    for (const child of Array.from(top.children)) {
        if (!(child instanceof HTMLElement)) continue;
        if (branches.has(child)) {
            child.setAttribute('data-corporate-editor-top-item', '');
            child.removeAttribute('data-corporate-editor-other-row');
        } else {
            child.setAttribute('data-corporate-editor-other-row', '');
            child.removeAttribute('data-corporate-editor-top-item');
        }
    }
    if (modes !== top) modes.setAttribute('data-corporate-editor-modes', '');
    top.style.setProperty('--corporate-editor-columns', String(Math.max(1, branches.size)));
    top.toggleAttribute('data-corporate-editor-scroll', top.scrollWidth > top.clientWidth + 2);
}

export default function RichTextEditor({ value, onChange, uploadUrl, toolbar = 'full', minHeight = 400 }: Props) {
    const wrapper = useRef<HTMLDivElement>(null);
    useEffect(() => {
        const root = wrapper.current;
        if (!root) return;
        let frame = 0;
        const schedule = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => compactToolbar(root, toolbar === 'icons'));
        };
        compactToolbar(root, toolbar === 'icons');
        schedule();
        // Re-apply when switching between Visual and Code or lazy-loading the editor.
        const observer = new MutationObserver(schedule);
        observer.observe(root, { childList: true, subtree: true });
        const resize = new ResizeObserver(schedule);
        resize.observe(root);
        return () => {
            cancelAnimationFrame(frame);
            observer.disconnect();
            resize.disconnect();
        };
    }, [toolbar]);

    const upload = async (file: File) => {
        if (toolbar === 'icons' || !uploadUrl) {
            throw new Error('Images are not supported in the short description.');
        }
        const form = new FormData();
        form.append('image', file);
        const response = await axios.post<{ url: string; path: string; temporary: boolean }>(
            uploadUrl, form, { headers: { Accept: 'application/json' } },
        );
        return response.data;
    };

    return (
        <div ref={wrapper} className={toolbar === 'icons' ? "corporate-rich-editor corporate-rich-editor--icons" : "corporate-rich-editor"}
            onSubmit={event => event.stopPropagation()}
            onKeyDown={event => {
                // Do not implicitly submit the host product form from a toolbar input.
                if (event.key !== 'Enter' || event.defaultPrevented) return;
                const target = event.target;
                if (target instanceof HTMLInputElement && target.form && !wrapper.current?.contains(target.form)) {
                    event.preventDefault();
                }
            }}>
            <TiptapEditor value={value} onChange={onChange} minHeight={minHeight} onImageUpload={upload} />
        </div>
    );
}
