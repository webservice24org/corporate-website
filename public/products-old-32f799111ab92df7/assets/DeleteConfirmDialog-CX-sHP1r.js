import{j as e}from"./app-V9qqTllU.js";import{h as D,b as u,c as h,d as x,e as m,f,g}from"./alert-dialog-gyEyacJk.js";import{T as j}from"./trash-2-vffyV9Z0.js";function y({open:t,onOpenChange:i,onConfirm:l,title:n="Delete item?",description:o,itemName:s,confirmLabel:a="Delete",cancelLabel:d="Cancel",processing:r=!1}){const c=s?`Are you sure you want to delete "${s}"? This action cannot be undone.`:"Are you sure you want to delete this item? This action cannot be undone.";return e.jsxs(D,{isOpen:t,onOpenChange:i,children:[e.jsxs(u,{children:[e.jsx("div",{className:"mb-2 flex size-11 items-center justify-center rounded-full bg-red-100 text-red-600",children:e.jsx(j,{className:"size-5"})}),e.jsx(h,{children:n}),e.jsx(x,{children:o??c})]}),e.jsxs(m,{children:[e.jsx(f,{isDisabled:r,children:d}),e.jsx(g,{onPress:l,isDisabled:r,className:`\r
                        bg-red-600\r
                        text-white\r
                        hover:bg-red-700\r
                        focus-visible:ring-red-600\r
                    `,children:r?"Deleting...":a})]})]})}export{y as D};
