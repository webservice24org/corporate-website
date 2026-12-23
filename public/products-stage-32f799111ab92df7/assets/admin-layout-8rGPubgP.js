import{b as j,a as h,j as e,L as d}from"./app-DjasMSXH.js";import{F as w,S as y,a as C,M,U as S}from"./FlashMessages-C5DGRbvq.js";import{u as v}from"./useAuthorization-DLqOBVwS.js";import{X as z}from"./x-Du1_03a2.js";import{L as U,P as N,a as A}from"./panels-top-left-CGGZkg5t.js";import{c as x}from"./createLucideIcon-B1whw-Ai.js";import{U as W}from"./users-Bhizmgzb.js";import{S as L}from"./shield-check-DJdbwUEW.js";import{C as _}from"./chevron-down-Bq3FsBzX.js";import{M as f}from"./mail-BIJvHN2t.js";const P=[["path",{d:"M22 17a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9.5C2 7 4 5 6.5 5H18c2.2 0 4 1.8 4 4v8Z",key:"1lbycx"}],["polyline",{points:"15,9 18,9 18,11",key:"1pm9c0"}],["path",{d:"M6.5 5C9 5 11 7 11 9.5V17a2 2 0 0 1-2 2",key:"15i455"}],["line",{x1:"6",x2:"7",y1:"10",y2:"10",key:"1e2scm"}]],u=x("mailbox",P);const $=[["path",{d:"M22 17a2 2 0 0 1-2 2H6.828a2 2 0 0 0-1.414.586l-2.202 2.202A.71.71 0 0 1 2 21.286V5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2z",key:"18887p"}],["path",{d:"M7 11h10",key:"1twpyw"}],["path",{d:"M7 15h6",key:"d9of3u"}],["path",{d:"M7 7h8",key:"af5zfr"}]],p=x("message-square-text",$);const F=[["rect",{width:"18",height:"18",x:"3",y:"3",rx:"2",key:"afitv7"}],["path",{d:"M3 15h18",key:"5xshup"}]],E=x("panel-bottom",F);const O=[["rect",{width:"18",height:"18",x:"3",y:"3",rx:"2",key:"afitv7"}],["path",{d:"M3 9h18",key:"1pudct"}]],D=x("panel-top",O);const H=[["path",{d:"M13 2a9 9 0 0 1 9 9",key:"1itnx2"}],["path",{d:"M13 6a5 5 0 0 1 5 5",key:"11nki7"}],["path",{d:"M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233 14 14 0 0 0 6.392 6.384",key:"9njp5v"}]],R=x("phone-call",H);function T({mobileOpen:n=!1,onMobileClose:o}){const{url:s}=j(),{can:a,canAny:r}=v(),i=r(["mail-settings.view","global-header.view","global-footer.view","floating-contact.view"]),c=i&&(s.startsWith("/admin/business-notifications")||s.startsWith("/admin/notification-history")||s.startsWith("/admin/sms-bd-settings")||s.startsWith("/admin/custom-sms")||s.startsWith("/admin/custom-mail")||s.startsWith("/admin/mail-settings")||s.startsWith("/admin/global/header")||s.startsWith("/admin/global/footer")||s.startsWith("/admin/global/floating-contact")),[g,b]=h.useState(c);h.useEffect(()=>{c&&b(!0)},[c]),h.useEffect(()=>{i||b(!1)},[i]);const t=()=>{o?.()};return e.jsxs(e.Fragment,{children:[n&&e.jsx("button",{type:"button","aria-label":"Close sidebar",onClick:t,className:"fixed inset-0 z-40 bg-black/50 lg:hidden"}),e.jsxs("aside",{className:`
                    fixed inset-y-0 left-0 z-50
                    flex w-72 flex-col
                    border-r border-slate-800
                    bg-slate-950 text-slate-300
                    transition-transform duration-300
                    lg:static lg:translate-x-0
                    ${n?"translate-x-0":"-translate-x-full"}
                `,children:[e.jsxs("div",{className:"flex h-16 items-center justify-between border-b border-slate-800 px-5",children:[e.jsxs(d,{href:"/admin/dashboard",onClick:t,className:"flex items-center gap-3",children:[e.jsx("div",{className:"flex size-9 items-center justify-center rounded-lg bg-emerald-600 font-bold text-white shadow-lg shadow-emerald-600/20",children:"C"}),e.jsxs("div",{children:[e.jsx("div",{className:"font-bold leading-none text-white",children:"Corporate"}),e.jsx("div",{className:"mt-1 text-[10px] font-semibold uppercase tracking-[0.18em] text-slate-500",children:"Administration"})]})]}),e.jsx("button",{type:"button","aria-label":"Close sidebar",onClick:t,className:"rounded-md p-2 text-slate-400 hover:bg-slate-800 hover:text-white lg:hidden",children:e.jsx(z,{className:"size-5"})})]}),e.jsxs("div",{className:"flex-1 overflow-y-auto px-3 py-5",children:[e.jsx("div",{className:"mb-3 px-3 text-[10px] font-bold uppercase tracking-[0.2em] text-slate-600",children:"Main"}),e.jsxs("nav",{className:"space-y-1",children:[a("dashboard.view")&&e.jsx(m,{href:"/admin/dashboard",label:"Dashboard",icon:U,currentUrl:s,exact:!0,onClick:t}),a("pages.view")&&e.jsx(m,{href:"/admin/pages",label:"Pages",icon:w,currentUrl:s,onClick:t}),a("contact-messages.view")&&e.jsx(m,{href:"/admin/contact-messages",label:"Contact Messages",icon:p,currentUrl:s,onClick:t}),a("newsletter.view")&&e.jsx(m,{href:"/admin/newsletter-subscribers",label:"Newsletter",icon:u,currentUrl:s,onClick:t}),a("users.view")&&e.jsx(m,{href:"/admin/users",label:"Users",icon:W,currentUrl:s,onClick:t}),a("roles.view")&&e.jsx(m,{href:"/admin/roles",label:"Roles & Permissions",icon:L,currentUrl:s,onClick:t})]}),i&&e.jsxs(e.Fragment,{children:[e.jsx("div",{className:"mb-3 mt-7 px-3 text-[10px] font-bold uppercase tracking-[0.2em] text-slate-600",children:"Configuration"}),e.jsxs("div",{children:[e.jsxs("button",{type:"button",onClick:()=>b(k=>!k),className:`
                                        flex w-full items-center gap-3
                                        rounded-lg px-3 py-2.5
                                        text-sm font-medium
                                        transition
                                        ${c?"bg-slate-800 text-white":"text-slate-400 hover:bg-slate-900 hover:text-white"}
                                    `,children:[e.jsx(y,{className:"size-5 shrink-0"}),e.jsx("span",{className:"flex-1 text-left",children:"Settings"}),e.jsx(_,{className:`
                                            size-4
                                            transition-transform
                                            duration-200
                                            ${g?"rotate-180":""}
                                        `})]}),g&&e.jsxs("div",{className:"ml-5 mt-1 border-l border-slate-800 pl-3",children:[a("mail-settings.view")&&e.jsx(l,{href:"/admin/mail-settings",label:"Mail Configuration",icon:f,currentUrl:s,onClick:t}),a("mail-settings.view")&&e.jsxs(e.Fragment,{children:[e.jsx(l,{href:"/admin/business-notifications",label:"Business Notifications",icon:f,currentUrl:s,onClick:t}),e.jsx(l,{href:"/admin/notification-history",label:"Delivery History",icon:u,currentUrl:s,onClick:t}),e.jsx(l,{href:"/admin/sms-bd-settings",label:"SMS.BD Settings",icon:p,currentUrl:s,onClick:t}),e.jsx(l,{href:"/admin/custom-sms",label:"Custom SMS",icon:p,currentUrl:s,onClick:t}),e.jsx(l,{href:"/admin/custom-mail",label:"Custom Email",icon:f,currentUrl:s,onClick:t})]}),a("global-header.view")&&e.jsx(l,{href:"/admin/global/header",label:"Header",icon:D,currentUrl:s,onClick:t}),a("global-footer.view")&&e.jsx(l,{href:"/admin/global/footer",label:"Footer",icon:E,currentUrl:s,onClick:t}),a("floating-contact.view")&&e.jsx(l,{href:"/admin/global/floating-contact",label:"Floating Contact",icon:R,currentUrl:s,onClick:t})]})]})]})]}),e.jsxs("div",{className:"border-t border-slate-800 p-3",children:[a("erp.dashboard.view")&&e.jsxs(d,{href:"/erp/dashboard",onClick:t,className:`
                                mb-1 flex w-full items-center
                                gap-3 rounded-lg
                                px-3 py-2.5
                                text-left text-sm
                                font-medium text-slate-400
                                transition
                                hover:bg-indigo-500/10
                                hover:text-indigo-400
                            `,children:[e.jsx(N,{className:"size-5"}),e.jsx("span",{children:"Open ERP"})]}),e.jsxs(d,{href:"/logout",method:"post",as:"button",className:`
                            flex w-full items-center
                            gap-3 rounded-lg
                            px-3 py-2.5
                            text-left text-sm
                            font-medium text-slate-400
                            transition
                            hover:bg-red-500/10
                            hover:text-red-400
                        `,children:[e.jsx(A,{className:"size-5"}),e.jsx("span",{children:"Logout"})]})]})]})]})}function m({href:n,label:o,icon:s,currentUrl:a,exact:r=!1,onClick:i}){const c=r?a===n:a.startsWith(n);return e.jsxs(d,{href:n,onClick:i,className:`
                relative flex items-center
                gap-3 rounded-lg
                px-3 py-2.5
                text-sm font-medium
                transition-all
                ${c?"bg-emerald-600 text-white shadow-lg shadow-emerald-950/20":"text-slate-400 hover:bg-slate-900 hover:text-white"}
            `,children:[e.jsx(s,{className:"size-5 shrink-0"}),e.jsx("span",{children:o}),c&&e.jsx("span",{className:"absolute right-2 size-1.5 rounded-full bg-white/70"})]})}function l({href:n,label:o,icon:s,currentUrl:a,onClick:r}){const i=a.startsWith(n);return e.jsxs(d,{href:n,onClick:r,className:`
                flex items-center gap-2.5
                rounded-lg px-3 py-2
                text-sm transition
                ${i?"bg-slate-800 font-medium text-emerald-400":"text-slate-500 hover:bg-slate-900 hover:text-slate-200"}
            `,children:[e.jsx(s,{className:"size-4 shrink-0"}),e.jsx("span",{children:o})]})}function Y({children:n}){const[o,s]=h.useState(!1),r=j().props.auth?.user,{can:i}=v();return e.jsxs("div",{className:"min-h-screen bg-slate-100",children:[e.jsx(C,{}),e.jsxs("div",{className:"flex min-h-screen",children:[e.jsx(T,{mobileOpen:o,onMobileClose:()=>s(!1)}),e.jsxs("div",{className:"min-w-0 flex-1",children:[e.jsxs("header",{className:"sticky top-0 z-30 flex h-16 items-center justify-between border-b bg-white/95 px-4 shadow-sm backdrop-blur sm:px-6 lg:px-8",children:[e.jsxs("div",{className:"flex items-center gap-3",children:[e.jsx("button",{type:"button",onClick:()=>s(!0),className:"rounded-lg border p-2 text-slate-600 hover:bg-slate-50 lg:hidden",children:e.jsx(M,{className:"size-5"})}),e.jsxs("div",{children:[e.jsx("h1",{className:"text-sm font-semibold text-slate-900 sm:text-base",children:"Corporate Website Admin"}),e.jsx("p",{className:"hidden text-xs text-slate-500 sm:block",children:"Manage website content and settings"})]})]}),e.jsxs("div",{className:"flex items-center gap-3",children:[i("erp.dashboard.view")&&e.jsxs(d,{href:"/erp/dashboard",className:`\r
                                        hidden items-center gap-2\r
                                        rounded-lg border\r
                                        border-indigo-200\r
                                        bg-indigo-50\r
                                        px-3 py-2\r
                                        text-sm font-medium\r
                                        text-indigo-700\r
                                        transition\r
                                        hover:bg-indigo-100\r
                                        md:flex\r
                                    `,children:[e.jsx(N,{className:"size-4"}),"ERP"]}),e.jsxs("div",{className:"hidden text-right sm:block",children:[e.jsx("div",{className:"text-sm font-semibold text-slate-800",children:r?.name??"Administrator"}),e.jsx("div",{className:"text-xs text-slate-500",children:r?.email??""})]}),e.jsx(d,{href:"/profile",className:"flex size-9 items-center justify-center rounded-full bg-slate-100 text-slate-600 transition hover:bg-slate-200",children:e.jsx(S,{className:"size-4"})})]})]}),e.jsx("main",{className:"p-4 sm:p-6 lg:p-8",children:n})]})]})]})}export{Y as A};
