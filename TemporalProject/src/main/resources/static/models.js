'use strict';
const $ = id => document.getElementById(id);
const groups = [
    ['ترجمه و کنترل کیفیت', 'پس از ترجمه، هر بخش با متن اصلی مقایسه می‌شود. فقط بخش‌های دارای ایراد اصلاح و دوباره بررسی می‌شوند.', {
        TRANSLATE:['ترجمهٔ متن کتاب','برگردان متن به زبان مقصد'],
        QUALITY_CONTROL:['بازبینی و اصلاح ترجمه','هر بخش را با اصل می‌سنجد، ایرادهای مهم را اصلاح می‌کند و نتیجه را دوباره می‌خواند']
    }],
    ['عنوان و اطلاعات کتاب', 'برای کارهای کوتاه می‌توانید از مدل سبک‌تر استفاده کنید.', {
        TRANSLATE_TITLE:['ترجمهٔ عنوان','فقط عنوان کتاب به فارسی'],
        ENRICH_METADATA:['تکمیل اطلاعات','عنوان و مشخصات کتاب'],
        WRITE_STORE_DESCRIPTION:['توضیح فروشگاه','معرفی کوتاه کتاب'],
        SET_CATEGORIES:['دسته‌بندی','انتخاب از فهرست موجود'],
        BUILD_FINAL_BOOK:['ساخت فایل نهایی','فقط در صورت نبود مشخصات نمایشی'],
        PUBLISH:['انتشار','فقط برای مشخصات مفقود نسخهٔ ترجمه‌شده']
    }],
    ['تصویر', 'هنگام ورود دستی تصویر، مدل تصویر فراخوانی نمی‌شود. سرویس API باید خروجی Base64 بدهد.', {
        BUILD_COVER:['جلد فروشگاه','فرایند یک‌مرحله‌ای جلد'],
        BUILD_COVER_ART:['تصویر خام جلد','پیش از اعمال قالب'],
        BUILD_POSTER:['پوستر','تصویر افقی فروشگاه']
    }]
];
let state, config, keys = {}, dirty = false;
const catalog = new Map();
const el = (tag, text, cls) => {
    const item = document.createElement(tag);
    if (text) item.textContent = text;
    if (cls) item.className = cls;
    return item;
};
function button(title, fn, cls) {
    const b = el('button', title, cls);
    b.onclick = fn;
    return b;
}
function field(name, input) {
    const label = el('label',name);
    input.dir = 'ltr';
    label.append(input);
    return label;
}
function message(text, bad=false) {
    $('status').textContent = text;
    $('status').className = bad ? 'bad' : '';
}
function change() {
    dirty = true;
    $('save').disabled = false;
    message('تغییرات هنوز ذخیره نشده‌اند.');
}
async function request(path='', data) {
    const response = await fetch('/settings/models'+path,{
        cache:'no-store', method:data ? 'POST' : 'GET',
        headers:{'X-Studio-Action':'models','Content-Type':'application/json'},
        body:data ? JSON.stringify(data) : undefined
    });
    if (!response.ok) throw Error(response.status);
    return response.json();
}
function tabs(providers) {
    $('stages').hidden = providers;
    $('providers').hidden = !providers;
    $('providersTab').setAttribute('aria-pressed',String(providers));
    $('stagesTab').setAttribute('aria-pressed',String(!providers));
    if (providers) drawProviders(); else drawStages();
}
$('stagesTab').onclick = () => tabs(false);
$('providersTab').onclick = () => tabs(true);
function modelList(id) {
    let list = $('list-'+id);
    if (!list) {
        list = el('datalist');
        list.id = 'list-'+id;
        document.body.append(list);
    }
    const names = new Set(catalog.get(id) || []);
    for (const choice of [...Object.values(state.defaults.stages),...Object.values(config.stages)])
        if (choice.provider===id && choice.model) names.add(choice.model);
    list.replaceChildren(...Array.from(names, name => new Option(name,name)));
    return list.id;
}
async function discover(id, source, after) {
    const profile = config.providers[id];
    const url = profile.url;
    source.disabled = true;
    const label = source.textContent;
    source.textContent = 'در حال اتصال…';
    try {
        const names = await request('/discover',{id,profile,key:keys[id]});
        if (config.providers[id]?.url !== url) return;
        catalog.set(id,names);
        modelList(id);
        message(names.length ? names.length.toLocaleString('fa-IR')+' مدل از '+profile.name+' دریافت شد.' : 'سرویس متصل است ولی مدلی گزارش نکرد.');
        after(names);
    } catch (e) {
        message(e.message==='400' ? 'نشانی سرویس یا کلید معتبر نیست.' :
            'اتصال به '+profile.name+' برقرار نشد. اجرای سرویس، نشانی و کلید را بررسی کنید.',true);
    } finally {
        source.disabled = false;
        source.textContent = label;
    }
}
function drawStages() {
    if (!config) return;
    $('stages').replaceChildren();
    for (const [title,hint,rows] of groups) {
        const section = el('section');
        const head = el('div',null,'bar sectionTitle');
        const info = el('div');
        info.append(el('h2',title),el('p',hint));
        const first = Object.keys(rows)[0];
        const copy = button('اعمال ردیف اول به این گروه',()=>{
            const choice = config.stages[first];
            if (!choice.model && choice.provider!=='codex') return message('ابتدا مدل ردیف اول را وارد کنید.',true);
            for (const stage of Object.keys(rows)) config.stages[stage]={...choice};
            change();
            drawStages();
        });
        head.append(info,copy);
        section.append(head);
        for (const [stage,[name,description]] of Object.entries(rows)) {
            const row = el('div',null,'row');
            const desc = el('div');
            desc.append(el('b',name),el('small',description));
            const choice = config.stages[stage];
            const provider = el('select');
            for (const [id,p] of Object.entries(config.providers)) provider.add(new Option(p.name,id));
            provider.value=choice.provider;
            const input=el('input');
            input.id='model-'+stage;
            input.maxLength=200;
            input.autocomplete='off';
            function sync() {
                input.value=choice.model;
                input.placeholder=choice.provider==='codex'?'پیش‌فرض Codex':'شناسهٔ مدل';
                input.setAttribute('list',modelList(choice.provider));
            }
            provider.onchange=()=>{
                choice.provider=provider.value;
                const standard=state.defaults.stages[stage];
                choice.model=standard.provider===provider.value ? standard.model : '';
                sync();
                change();
            };
            input.oninput=()=>{choice.model=input.value.trim(); change();};
            sync();
            const fetchModels=button('فهرست مدل‌ها',()=>discover(choice.provider,fetchModels,names=>{
                input.focus();
                if (names.length && input.showPicker) {
                    try { input.showPicker(); } catch {}
                }
            }));
            row.append(desc,field('سرویس',provider),field('مدل',input),fetchModels);
            section.append(row);
        }
        $('stages').append(section);
    }
}
function drawProviders() {
    if (!config) return;
    $('profiles').replaceChildren();
    for (const [id,profile] of Object.entries(config.providers)) {
        const section=el('section'), top=el('div',null,'bar');
        const name=el('h2',profile.name);
        name.dir='auto';
        const result=el('p',null,'result');
        result.dir='ltr';
        const test=button('بررسی اتصال و مدل‌ها',()=>discover(id,test,names=>result.textContent=names.join('  ·  ')));
        top.append(name,test);
        section.append(top);
        if (id==='codex') {
            section.append(el('p','از ورود فعلی Codex روی همین سیستم استفاده می‌شود.'));
        } else {
            const row=el('div',null,'fields');
            const title=el('input'), url=el('input'), key=el('input');
            title.value=profile.name;
            title.maxLength=60;
            title.readOnly=id==='openai';
            title.oninput=()=>{name.textContent=profile.name=title.value.trim(); change();};
            url.value=profile.url;
            url.readOnly=id==='openai';
            url.placeholder='https://example.com/v1';
            url.oninput=()=>{
                profile.url=url.value.trim().replace(/\/+$/,'');
                catalog.delete(id);
                result.textContent='';
                key.value='';
                keys[id]='';
                key.placeholder='کلید جدید';
                change();
            };
            key.type='password';
            key.autocomplete='new-password';
            key.value=keys[id]||'';
            key.placeholder=state.keyed.includes(id) && keys[id]===undefined?'کلید فعال است':'اختیاری';
            key.oninput=()=>{keys[id]=key.value.trim(); change();};
            const clear=button('پاک کردن کلید',()=>{keys[id]='';key.value='';key.placeholder='حذف پس از ذخیره';change();});
            row.append(field('نام سرویس',title),field('نشانی پایه',url),field('کلید API',key),clear);
            section.append(row);
            if (!state.defaults.providers[id]) {
                section.append(button('حذف سرویس',()=>{
                    if (Object.values(config.stages).some(s=>s.provider===id)) return message('ابتدا سرویس مراحل وابسته را تغییر دهید.',true);
                    delete config.providers[id];
                    delete keys[id];
                    change(); drawProviders();
                },'danger'));
            }
            if (id==='openai') section.append(el('p','در نبود کلید ذخیره‌شده، کلید محیط اجرای ورکر استفاده می‌شود.'));
        }
        section.append(result);
        $('profiles').append(section);
    }
}
$('add').onclick=()=>{
    if (!config) return;
    const id='api-'+crypto.randomUUID();
    config.providers[id]={name:'سرویس جدید',url:''};
    change();drawProviders();
    $('profiles').lastChild.scrollIntoView({block:'center'});
    $('profiles').lastChild.querySelector('input').select();
};
function load(data) {
    state=data;
    config=structuredClone(data.config);
    keys={}; dirty=false;
    $('save').disabled=true;
    drawStages(); drawProviders();
}
$('reset').onclick=()=>{
    if (!state) return;
    config.stages=structuredClone(state.defaults.stages);
    change();tabs(false);
};
$('save').onclick=async()=>{
    for (const [id,p] of Object.entries(config.providers)) {
        if (!p.name || (id!=='codex' && !p.url)) {
            tabs(true);return message('نام و نشانی سرویس را کامل کنید.',true);
        }
    }
    for (const [stage,choice] of Object.entries(config.stages)) {
        if (!choice.model && choice.provider!=='codex') {
            tabs(false);$('model-'+stage).focus();return message('شناسهٔ مدل را انتخاب یا وارد کنید.',true);
        }
    }
    $('save').disabled=true;
    document.querySelector('main').inert=true;
    try {
        load(await request('',{config,keys}));
        message('ذخیره شد. انتخاب‌های جدید از مرحلهٔ بعدی اعمال می‌شوند.');
    } catch (e) {
        message(e.message==='400'?'نشانی HTTPS یا localhost و مشخصات مدل‌ها را بررسی کنید.':'ذخیره انجام نشد. دسترسی فایل و رمزگذاری ویندوز را بررسی کنید.',true);
        $('save').disabled=false;
    } finally {document.querySelector('main').inert=false;}
};
window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue='';}});
request().then(data=>{load(data);message('تنظیمات این رایانه');}).catch(()=>message('تنظیمات بارگذاری نشد. ارتباط با ورکر را بررسی کنید.',true));
