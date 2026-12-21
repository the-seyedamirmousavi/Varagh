const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(__dirname + '/../../main/resources/static/artwork.js', 'utf8');
const tick = () => new Promise(resolve => setImmediate(resolve));
const image = new File(['mock'], 'test.png', {type:'image/png'});

async function dashboard() {
    const nodes = {}, posts = [], clipboard = {};
    const $ = id => nodes[id] ??= {removeAttribute(){}, getBoundingClientRect:()=>({bottom:1})};
    Object.assign($('sample'), {naturalWidth:600, naturalHeight:900, decode:async()=>{}});
    let paste, refresh, current = {id:'cover', poster:false};
    vm.runInNewContext(source, {
        $, num:String, File, URL, FormData, navigator:{clipboard},
        document:{addEventListener:(name, fn)=>{if(name==='paste') paste=fn;}},
        setInterval:fn=>{refresh=fn;},
        fetch:async(path, options)=>{
            if (options.method==='POST') posts.push({path,body:options.body});
            return {ok:true,json:async()=>({current,count:1,enabled:true})};
        },
    });
    await tick();
    return {$, posts, clipboard, change:job=>{current=job;return refresh();},
        paste:async(files,items=[])=>{
            let prevented=false;
            paste({target:{},clipboardData:{files,items},preventDefault(){prevented=true;}});
            await tick();
            return prevented;
        }};
}

test('paste previews the image and sends only on approval', async()=>{
    const { $, posts, paste }=await dashboard();
    assert.equal(await paste([]),false);
    assert.equal(await paste([image]),true);
    assert.equal($('approve').disabled,false);
    assert.equal(posts.length,0);
    $('approve').onclick();
    await tick();
    assert.equal(posts[0].path,'/artwork/cover/approve');
    assert.equal(posts[0].body.get('image').name,'test.png');
});

test('clipboard item fallback respects orientation, size and active job', async()=>{
    const {$,paste,change}=await dashboard();
    await change({id:'poster',poster:true});
    await paste([image]);
    assert.equal($('approve').disabled,true);
    Object.assign($('sample'),{naturalWidth:1280,naturalHeight:720});
    await paste([], [{kind:'file',type:image.type,getAsFile:()=>image}]);
    assert.equal($('approve').disabled,false);
    await paste([{type:image.type,size:21*1024*1024}]);
    assert.equal($('approve').disabled,true);
    await change(null);
    assert.equal(await paste([image]),false);
});

test('explicit clipboard read ignores late replies after a task switch', async()=>{
    const {$,clipboard,change}=await dashboard();
    let done;
    clipboard.read=()=>new Promise(resolve=>{done=resolve;});
    const pending=$('paste').onclick();
    await change({id:'new',poster:false});
    const items=[{types:[image.type],getType:async()=>image}];
    done(items);
    await pending;
    assert.equal($('approve').disabled,true);
    clipboard.read=async()=>items;
    await $('paste').onclick();
    assert.equal($('approve').disabled,false);
});
