import type { SectionGroup,SectionField,SectionSettings } from '../types';
import { Blogs,Events,Certificates } from '../sections/Content/ContentSections';
import { backgroundFields,typographyFields,alignmentFields,advancedFields } from '../fields';
const defaults:SectionSettings={title:'',description:'',columns:'3',background_type:'color',background_color:'#f8fafc',background_image:'',title_font_size:38,text_font_size:16,title_color:'#0f172a',text_color:'#475569',accent_color:'#047857',card_color:'#ffffff',card_radius:18,text_alignment:'center',margin_top:0,margin_bottom:0,padding_top:80,padding_bottom:80,padding_horizontal:24,container_width:'xl',hide_desktop:false,hide_tablet:false,hide_mobile:false,section_id:'',custom_class:''};
const content:SectionField[]=[{key:'title',label:'Section title',type:'text',maxLength:150},{key:'description',label:'Section description',type:'textarea',rows:3,maxLength:500}];
const styles:SectionField[]=[
    {key:'columns',label:'Columns',type:'select',group:'style',panel:'cards',options:[{label:'2 columns',value:'2'},{label:'3 columns',value:'3'},{label:'4 columns',value:'4'}]},
    {key:'card_color',label:'Card background',type:'color',group:'style',panel:'cards'},
    {key:'card_radius',label:'Card corner radius (px)',type:'number',group:'style',panel:'cards'},
    ...backgroundFields,...typographyFields,...alignmentFields,...advancedFields
];
const feedDefaults={limit:6,show_date:true,show_excerpt:true,show_all:true,link_label:'View all articles'};
const feedFields:SectionField[]=[
    {key:'limit',label:'Number of cards (1–12)',type:'number'},
    {key:'show_date',label:'Show date',type:'checkbox'},
    {key:'show_excerpt',label:'Show excerpt',type:'checkbox'},
    {key:'show_all',label:'Show view-all button',type:'checkbox'},
    {key:'link_label',label:'View-all button label',type:'text',maxLength:60,visibleWhen:{field:'show_all',equals:true}},
];
export const blogRegistry:SectionGroup={type:'blogs',label:'Blog posts',designs:[{id:'blogs-01',label:'Latest articles',description:'Responsive cards from published blog posts.',component:Blogs,defaultSettings:{...defaults,...feedDefaults,title:'Latest insights',description:'Explore our latest articles and updates.'},fields:[...content,...feedFields,...styles]}]};
export const eventRegistry:SectionGroup={type:'events',label:'Events',designs:[{id:'events-01',label:'Event cards',description:'Upcoming or past published events with dates and venues.',component:Events,defaultSettings:{...defaults,...feedDefaults,title:'Upcoming events',description:'Discover our events and activities.',event_filter:'upcoming',link_label:'View all events'},fields:[...content,{key:'event_filter',label:'Display events',type:'select',options:[{label:'Upcoming / ongoing',value:'upcoming'},{label:'Past events',value:'past'},{label:'All events',value:'all'}]},...feedFields,...styles]}]};
const item={image:'',caption:'',issuer:'',year:'',alt:''};
export const certificateRegistry:SectionGroup={type:'certificates',label:'Certificates',designs:[{id:'certificates-01',label:'Certificate showcase',description:'Framed certificates with captions, issuer and year.',component:Certificates,defaultSettings:{...defaults,title:'Certifications & achievements',description:'Explore our certifications and achievements.',items:[{...item}],image_height:270},fields:[...content,{key:'items',label:'Certificates',type:'repeater',itemLabel:'Certificate',min:0,max:30,defaultItem:item,fields:[{key:'image',label:'Certificate image',type:'image'},{key:'caption',label:'Caption',type:'text',maxLength:160},{key:'issuer',label:'Issuing organization',type:'text',maxLength:160},{key:'year',label:'Year / date',type:'text',maxLength:30},{key:'alt',label:'Image alt text',type:'text',maxLength:200}]},{key:'image_height',label:'Certificate image height (150–500 px)',type:'number',group:'style',panel:'cards'},...styles]}]};
