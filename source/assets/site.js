'use strict';
const $ = id => document.getElementById(id);
const number = value => Number(value).toLocaleString();
const root = new URL('../data/', document.currentScript.src);
let manifest, sequence=0, rankingRequest, lookupRequest, lookupSequence=0;
const chunkCache=new Map();
const configured = document.querySelector('meta[name="atlas-data-url"]')?.content;
const dataRoot = configured ? new URL(configured.endsWith('/')?configured:configured+'/',document.baseURI) : root;
const catalogCache=new Map();
const hasOwn=(object,key)=>Object.prototype.hasOwnProperty.call(object,key);
function versionGroup(path) {
    let match=path.match(/^rank\/([A-Za-z0-9]+)\/([a-z_]+)\/(\d+)\.json$/);
    if(match)return 'rank/'+match[1]+'/'+match[2]+'/'+Math.floor((Number(match[3])-1)/(manifest.version_block_size||128));
    match=path.match(/^rank\/([A-Za-z0-9]+)\/[a-z_-]+\.json$/);
    if(match)return 'rank/'+match[1]+'/index';
    match=path.match(/^users\/([0-9a-f]{2,4})\.json$/);
    if(match)return 'users/'+match[1].slice(0,Math.max(1,match[1].length-2));
    return null;
}
async function readJson(path,signal,version=null,verified=false,reload=false) {
    const compressed=manifest?.compression==='gzip'&&!['manifest.json','coverage.json'].includes(path);
    const url=new URL(path+(compressed?'.gz':''),dataRoot);
    if(version)url.searchParams.set('v',version);
    const cache=reload?'reload':verified?'force-cache':path==='manifest.json'?'no-cache':'default';
    const res=await fetch(url,{signal,cache});
    if(!res.ok)throw new Error(verified&&res.status===404?'Dataset version changed; reload this page.':'HTTP '+res.status);
    let bytes=new Uint8Array(await res.arrayBuffer());
    if(compressed&&bytes[0]===31&&bytes[1]===139){
        const stream=new Blob([bytes]).stream().pipeThrough(new DecompressionStream('gzip'));
        bytes=new Uint8Array(await new Response(stream).arrayBuffer());
    }
    if(verified){
        const hash=await crypto.subtle.digest('SHA-256',bytes);
        const digest=Array.from(new Uint8Array(hash).slice(0,16),b=>b.toString(16).padStart(2,'0')).join('');
        if(digest!==version){
            // A stale browser response or a new Pages deployment may have
            // arrived after the manifest. Retry from the origin once, never
            // combine mismatched pages with an older rank/count index.
            if(!reload)return readJson(path,signal,version,true,true);
            throw new Error('Dataset version changed; reload this page.');
        }
    }
    return JSON.parse(new TextDecoder().decode(bytes));
}
async function get(path,signal) {
    if(path==='manifest.json')return readJson(path,signal);
    const group=manifest?.asset_versions?versionGroup(path):null;
    if(group!==null){
        if(!hasOwn(manifest.asset_versions,group))throw new Error('HTTP 404');
        let versions=manifest.asset_versions[group];
        if(typeof versions==='string'){
            let entries=catalogCache.get(group);
            if(!entries){
                entries=await readJson('versions/'+group+'.json',signal,versions,true);
                if(signal?.aborted)throw new DOMException('Aborted','AbortError');
                catalogCache.set(group,entries);
                if(catalogCache.size>16)catalogCache.delete(catalogCache.keys().next().value);
            }
            versions=entries;
        }
        const file=path.slice(path.lastIndexOf('/')+1);
        if(!hasOwn(versions,file))throw new Error('HTTP 404');
        return readJson(path,signal,versions[file],true);
    }
    return readJson(path,signal,manifest?.generated_at||null);
}
function profileRows(entries,name) {
    if(manifest.profile_encoding!=='sparse-columns-v1'){
        return entries.filter(item=>item.login.toLowerCase()===name);
    }
    const [ids,logins,columns]=entries;
    if(ids.length!==logins.length)throw new Error('Invalid profile shard');
    const found=[];
    for(let i=0;i<logins.length;i++){
        if(logins[i].toLowerCase()!==name)continue;
        const row={id:ids[i],login:logins[i],...manifest.profile_defaults};
        for(const key of Object.keys(manifest.profile_defaults)){
            const values=columns[key];
            if(values===undefined)continue;
            if(Array.isArray(values)){
                if(values.length!==logins.length)throw new Error('Invalid profile column');
                row[key]=values[i];
            }else{
                const sparse=values.s;
                if(!Array.isArray(sparse)||sparse.length%2!==0)throw new Error('Invalid sparse profile column');
                let index=-1;
                for(let j=0;j<sparse.length;j+=2){
                    if(!Number.isInteger(sparse[j])||sparse[j]<1)throw new Error('Invalid profile offset');
                    index+=sparse[j];
                    if(index===i){row[key]=sparse[j+1];break;}
                    if(index>i)break;
                }
            }
        }
        found.push(row);
    }
    return found;
}
function el(tag,text,cls) {
    const node=document.createElement(tag);
    if(text!==undefined) node.textContent=text;
    if(cls) node.className=cls;
    return node;
}
function account(login) {
    const link=el('a',login);
    link.href='https://github.com/'+encodeURIComponent(login);
    return link;
}
function option(select,value,label) {
    const node=el('option',label);
    node.value=value;
    select.append(node);
}
async function cached(path,signal) {
    if(chunkCache.has(path)){
        const entry=chunkCache.get(path);
        chunkCache.delete(path);chunkCache.set(path,entry);
        return entry;
    }
    const data=await get(path,signal);
    if(signal?.aborted)throw new DOMException('Aborted','AbortError');
    chunkCache.set(path,data);
    if(chunkCache.size>12)chunkCache.delete(chunkCache.keys().next().value);
    return data;
}

// Sparse prefix counts permit random access into a filtered shared stream.
async function indexedRows(index,begin,end,path,filter,signal) {
    const rows=[];
    if(begin>=end)return rows;
    let lo=0,hi=index.length;
    while(lo<hi){
        const mid=(lo+hi)>>1;
        if(index[mid][1]<=begin)lo=mid+1;else hi=mid;
    }
    for(let i=lo;i<index.length;i++){
        const previous=i?index[i-1][1]:0;
        if(previous>=end)break;
        const data=await cached(path(index[i][0]),signal);
        const matching=data.filter(filter);
        if(matching.length!==index[i][1]-previous)throw new Error('Invalid shared ranking index');
        rows.push(...matching.slice(Math.max(0,begin-previous),Math.min(matching.length,end-previous)));
    }
    if(rows.length!==end-begin)throw new Error('Incomplete shared ranking page');
    return rows;
}

async function rankingRows(region,metric,info,offset,size,signal) {
    const chunkSize=manifest.chunk_size||manifest.page_size;
    const positive=info.positive_count??info.count;
    const stop=Math.min(offset+size,info.count);
    const rows=[];
    const positiveEnd=Math.min(stop,positive);
    if(info.positive_from_world&&offset<positiveEnd){
        const index=await cached('rank/'+region+'/'+metric+'-index.json',signal);
        rows.push(...await indexedRows(index,offset,positiveEnd,
            chunk=>'rank/world/'+metric+'/'+chunk+'.json',row=>row[1]===region,signal));
    }else{
        for(let pos=offset;pos<positiveEnd;){
            const chunk=Math.floor(pos/chunkSize)+1;
            const data=await cached('rank/'+region+'/'+metric+'/'+chunk+'.json',signal);
            const within=pos%chunkSize;
            const n=Math.min(stop-pos,positive-pos,data.length-within);
            if(n<=0)throw new Error('Invalid ranking chunk');
            rows.push(...data.slice(within,within+n));
            pos+=n;
        }
    }
    if(stop<=positive||!info.zero_count)return rows;
    const begin=Math.max(0,offset-positive), end=stop-positive;
    const index=(await cached('rank/'+region+'/zero-index.json',signal))[metric];
    const bit=manifest.zero_masks[metric];
    const source=info.zero_from_world?'world':region;
    const zeros=await indexedRows(index,begin,end,
        chunk=>'rank/'+source+'/zero/'+chunk+'.json',
        row=>(row[5]&bit)!==0 && (!info.zero_from_world||row[1]===region),signal);
    for(const [login,country,bot,sampled,status] of zeros){
        rows.push([login,country,0,bot,sampled,status]);
    }
    if(rows.length!==stop-offset)throw new Error('Incomplete ranking page');
    return rows;
}

async function render() {
    const seq=++sequence;
    rankingRequest?.abort();
    rankingRequest=new AbortController();
    const region=$('region').value, metric=$('metric').value;
    const info=manifest.regions[region].metrics[metric];
    const max=Math.max(1,info.pages);
    const page=Math.max(1,Math.min(max,parseInt($('page').value,10)||1));
    $('page').value=page;
    $('page').max=max;
    $('prev').disabled=page<=1;
    $('next').disabled=page>=max;
    $('rows').replaceChildren();
    $('ranking-status').textContent='Loading…';
    try {
        const offset=(page-1)*manifest.page_size;
        const rows=await rankingRows(region,metric,info,offset,manifest.page_size,rankingRequest.signal);
        if(seq!==sequence) return;
        for(const [i,[login,country,value,bot,sampled,status]] of rows.entries()) {
            const tr=el('tr');
            tr.append(el('td',number((page-1)*manifest.page_size+i+1)));
            const user=el('td');user.append(account(login));
            if(bot) user.append(el('span',' · bot','tag'));
            tr.append(user,el('td',country==='ZZ'?'Unknown':country),el('td',number(value)));
            tr.append(el('td',sampled?sampled.slice(0,10)+(status==='retry'?' · retry pending':''):'Pending'));
            $('rows').append(tr);
        }
        const total=manifest.regions[region].metrics.events.count;
        $('ranking-status').textContent=number(info.count)+' accounts with this metric; '+number(total-info.count)+' pending. Page '+page+' of '+max+'. Counts are samples, not a complete GitHub census.';
    } catch(error) {
        if(seq===sequence) $('ranking-status').textContent='Unable to load this page. '+error.message;
    }
}
$('lookup').addEventListener('submit',async event=>{
    event.preventDefault();
    const seq=++lookupSequence;
    lookupRequest?.abort();
    lookupRequest=new AbortController();
    const signal=lookupRequest.signal;
    const name=$('login').value.trim().toLowerCase(), target=$('profile');
    if(!manifest){target.replaceChildren(el('p','Dataset not loaded yet.'));return;}
    target.replaceChildren(el('p','Looking up '+name+'…'));
    if(!/^[a-z0-9_-]+(?:\[bot\])?$/.test(name)) {target.replaceChildren(el('p','Invalid GitHub login.'));return;}
    try {
        const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(name));
        const bucket=Array.from(new Uint8Array(digest),b=>b.toString(16).padStart(2,'0')).join('').slice(0,manifest.profile_prefix||2);
        let entries;
        try {entries=await cached('users/'+bucket+'.json',signal);}
        catch(error){
            // For schema 6, absence in the catalog indicates a missing shard.
            // A listed object returning 404 instead indicates a publication race.
            if(error.message==='HTTP 404')entries=null;else throw error;
        }
        if(seq!==lookupSequence||$('login').value.trim().toLowerCase()!==name)return;
        const rows=entries?profileRows(entries,name):[];
        if(!rows.length){target.replaceChildren(el('p','Not discovered in this snapshot. This is not evidence of zero activity.'));return;}
        target.replaceChildren();
        if(rows.length>1)target.append(el('p','Multiple recorded accounts share this login. The identities are listed separately.'));
        for(const row of rows){
            const title=el('h3');title.append(rows.length===1?account(row.login):el('span',row.login));
            const grid=el('div',undefined,'profile-grid');
            for(const [metric,label] of Object.entries(manifest.metrics)){
                const cell=el('div',label);cell.append(el('strong',row[metric]===null?'Pending':number(row[metric])));grid.append(cell);
            }
            target.append(title,el('p','GitHub ID: '+row.id+' · Country: '+(row.country==='ZZ'?'Unknown':row.country)+' · GitHub sample: '+(row.metrics_at||'Pending')+' · Window: '+(row.window_start||'Unknown')+' — '+(row.window_end||'Unknown')),grid);
        }
    }catch(error){
        if(seq===lookupSequence&&!signal.aborted&&$('login').value.trim().toLowerCase()===name)target.replaceChildren(el('p','Lookup unavailable: '+error.message,'error'));
    }
});
async function init() {
    try{
        manifest=await get('manifest.json');
        $('accounts').textContent=number(manifest.accounts);
        $('known').textContent=number(manifest.metrics_known);
        const hours=manifest.archive.reduce((n,s)=>n+Number(s.hours),0);
        $('hours').textContent=number(hours);
        const sources=manifest.archive.map(s=>s.source+': '+number(s.hours)+'h').join(' / ');
        $('coverage').textContent='Partial index · '+number(manifest.accounts-manifest.metrics_known)+' accounts awaiting GitHub metrics · '+number(hours)+' archive hours processed ('+sources+'; source gaps possible) · generated '+manifest.generated_at+'.';
        if(manifest.countries_resolved!==undefined) $('coverage').textContent+=' '+number(manifest.profiles_checked)+' locations checked; '+number(manifest.countries_resolved??0)+' accounts assigned a country.';
        const weak=manifest.archive_quality?.legacy_hours_after_mirror_start;
        if(weak) $('coverage').textContent+=' '+weak+' older low-fidelity hours await source verification.';
        const reviewPending=manifest.archive_quality?.review_hours_pending;
        if(reviewPending) $('coverage').textContent+=' Review counts are partial: '+number(reviewPending)+' processed hours await one-time correction.';
        $('region').replaceChildren();for(const [code,region] of Object.entries(manifest.regions))option($('region'),code,region.name);
        $('metric').replaceChildren();for(const [key,label] of Object.entries(manifest.metrics))option($('metric'),key,label);
        $('metric').value=manifest.metrics_known?'commits':'events';
        for(const id of ['region','metric'])$(id).addEventListener('change',()=>{$('page').value=1;render();});
        $('prev').addEventListener('click',()=>{$('page').value=Number($('page').value)-1;render();});
        $('next').addEventListener('click',()=>{$('page').value=Number($('page').value)+1;render();});
        $('go').addEventListener('click',render);
        $('page').addEventListener('keydown',e=>{if(e.key==='Enter')render();});
        await render();
    }catch(error){$('coverage').textContent='Dataset unavailable. '+error.message;}
}
init();
