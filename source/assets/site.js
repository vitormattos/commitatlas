'use strict';
const $ = id => document.getElementById(id);
const number = value => Number(value).toLocaleString();
const root = new URL('../data/', document.currentScript.src);
const siteRoot = new URL('../',document.currentScript.src);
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
function expandColumns(columns,defaults,n){
    const expanded=Array.from({length:n},()=>({...defaults}));
    for(const key of Object.keys(defaults)){
        const values=columns[key];
        if(values===undefined)continue;
        if(Array.isArray(values)){
            if(values.length!==n)throw new Error('Invalid column length');
            values.forEach((value,i)=>expanded[i][key]=value);
        }else{
            const sparse=values.s;
            if(!Array.isArray(sparse)||sparse.length%2)throw new Error('Invalid sparse column');
            let i=-1;
            for(let j=0;j<sparse.length;j+=2){
                if(!Number.isInteger(sparse[j])||sparse[j]<1)throw new Error('Invalid sparse offset');
                i+=sparse[j];
                if(i>=n)throw new Error('Sparse offset out of bounds');
                expanded[i][key]=sparse[j+1];
            }
        }
    }
    return expanded;
}
function decodeProfiles(data){
    let [ids,logins,columns]=data;
    if(!Array.isArray(ids)){
        if(typeof ids?.u32!=='string'||!Number.isInteger(ids.n)||ids.n!==logins.length||ids.n<1||ids.n>(manifest.profile_chunk_size||4096))
            throw new Error('Invalid packed profile IDs');
        const raw=atob(ids.u32);
        if(raw.length!==ids.n*4)throw new Error('Invalid packed profile ID length');
        const values=new Uint8Array(raw.length);
        for(let i=0;i<raw.length;i++)values[i]=raw.charCodeAt(i);
        const view=new DataView(values.buffer);
        ids=Array.from({length:ids.n},(_,i)=>view.getUint32(i*4,true));
        if(ids.some(id=>id===0))throw new Error('Invalid profile ID');
    }
    if(ids.length!==logins.length)throw new Error('Invalid profile block');
    return expandColumns(columns,manifest.profile_defaults,ids.length).map((r,i)=>({...r,id:ids[i],login:logins[i]}));
}
function decodeRankCounts(values,n){
    if(Array.isArray(values)){
        if(values.length!==n)throw new Error('Invalid rank count vector');
        return values;
    }
    const runs=values?.runs;
    if(!Array.isArray(runs)||runs.length%2)throw new Error('Invalid rank count runs');
    const counts=[];
    for(let i=0;i<runs.length;i+=2){
        const value=runs[i],length=runs[i+1];
        if(!Number.isSafeInteger(value)||value<0||!Number.isInteger(length)||length<1||counts.length+length>n)
            throw new Error('Invalid rank count run');
        for(let j=0;j<length;j++)counts.push(value);
    }
    if(counts.length!==n)throw new Error('Incomplete rank count runs');
    return counts;
}
function decodeRanks(data){
    const [logins,encoded,columns]=data;
    const counts=decodeRankCounts(encoded,logins.length);
    return expandColumns(columns,{country:'ZZ',bot:0,metrics_at:null,status:'pending'},logins.length)
        .map((r,i)=>[logins[i],r.country,counts[i],Boolean(r.bot),r.metrics_at,r.status]);
}
function decodeRankOrdinals(data){
    if(!Number.isInteger(data.n)||data.n<1||data.n>(manifest.chunk_size||1000)||typeof data.r!=='string')
        throw new Error('Invalid profile reference block');
    const raw=atob(data.r),ordinals=[];
    let offset=0,previous=0;
    while(offset<raw.length&&ordinals.length<data.n){
        let value=0,factor=1,byte;
        do{
            if(offset>=raw.length||factor>2**49)throw new Error('Invalid profile reference integer');
            byte=raw.charCodeAt(offset++);
            value+=(byte&127)*factor;factor*=128;
        }while(byte&128);
        if(!Number.isSafeInteger(value))throw new Error('Invalid profile reference delta');
        const delta=value%2?-(value+1)/2:value/2;
        const ordinal=previous+delta;
        if(!Number.isSafeInteger(ordinal)||ordinal<0||ordinal>=manifest.accounts)
            throw new Error('Profile reference out of range');
        ordinals.push(ordinal);previous=ordinal;
    }
    if(offset!==raw.length||ordinals.length!==data.n)throw new Error('Incomplete profile references');
    return ordinals;
}
async function decodeRankReferences(data,metric,signal){
    const ordinals=decodeRankOrdinals(data);
    const size=manifest.profile_chunk_size;
    if(!Number.isInteger(size)||size<1)throw new Error('Invalid profile block size');
    const blocks=[...new Set(ordinals.map(o=>Math.floor(o/size)+1))];
    if(blocks.length>3)throw new Error('Excessive profile reference fan-out');
    const values=new Map(await Promise.all(blocks.map(async b=>[b,await cached('rank/world/profiles/'+b+'.json',signal)])));
    return ordinals.map(o=>{
        const r=values.get(Math.floor(o/size)+1)?.[o%size];
        if(!r||!Number.isSafeInteger(r[metric])||r[metric]<0)throw new Error('Invalid referenced rank value');
        return [r.login,r.country,r[metric],Boolean(r.bot),r.metrics_at,r.status];
    });
}
async function lookupProfiles(name,signal){
    if(manifest.profile_encoding==='ordered-columns-v1'){
        const bounds=await cached('rank/world/profile-index.json',signal);
        let lo=0,hi=bounds.length;
        while(lo<hi){const mid=(lo+hi)>>1;if(bounds[mid]<name)lo=mid+1;else hi=mid;}
        const rows=[];
        for(let i=lo;i<bounds.length;i++){
            const data=await cached('rank/world/profiles/'+(i+1)+'.json',signal);
            rows.push(...data.filter(r=>r.login.toLowerCase()===name));
            if(bounds[i]>name)break;
        }
        return rows;
    }
    const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(name));
    const bucket=Array.from(new Uint8Array(digest),b=>b.toString(16).padStart(2,'0')).join('').slice(0,manifest.profile_prefix||2);
    try{return profileRows(await cached('users/'+bucket+'.json',signal),name);}
    catch(error){if(error.message==='HTTP 404')return [];throw error;}
}
function el(tag,text,cls) {
    const node=document.createElement(tag);
    if(text!==undefined) node.textContent=text;
    if(cls) node.className=cls;
    return node;
}
function account(login,id=null,linked=true) {
    const link=el(linked?'a':'span',undefined,'account');
    if(linked)link.href='https://github.com/'+encodeURIComponent(login);
    const avatar=el('span',undefined,'avatar');
    avatar.setAttribute('aria-hidden','true');
    avatar.append(el('span',login.slice(0,1).toUpperCase(),'avatar-fallback'));
    const identity=Number.isSafeInteger(id)&&id>0?'u/'+id:
        (/^[a-z0-9_-]+(?:\[bot\])?$/i.test(login)?encodeURIComponent(login):null);
    if(identity){
        const image=el('img');
        image.alt='';
        image.width=32;image.height=32;
        image.loading='lazy';image.decoding='async';image.fetchPriority='low';
        image.referrerPolicy='no-referrer';
        image.addEventListener('error',()=>image.remove(),{once:true});
        image.src='https://avatars.githubusercontent.com/'+identity+'?s=64&v=4';
        avatar.append(image);
    }
    link.append(avatar,el('span',login,'account-name'));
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
    let data=await get(path,signal);
    if(manifest.schema>=7){
        if(/^rank\/world\/profiles\/\d+\.json$/.test(path))data=decodeProfiles(data);
        else {
            const rank=path.match(/^rank\/[^/]+\/(commits|contributions|all_contributions|events|pushes|prs|issues|reviews)\/\d+\.json$/);
            if(rank)data=manifest.schema>=8&&data?.r!==undefined?await decodeRankReferences(data,rank[1],signal):decodeRanks(data);
        }
    }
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
    const materialized=info.materialized_count??positive;
    const positiveEnd=Math.min(stop,materialized);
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
    if(info.shared_values&&stop>materialized&&offset<positive){
        let base=materialized;
        for(const [value,count] of info.shared_values){
            const begin=Math.max(0,offset-base),end=Math.min(count,stop-base);
            if(begin<end){
                const index=await cached('rank/'+region+'/'+metric+'_ties/'+value+'.json',signal);
                const matches=await indexedRows(index,begin,end,
                    chunk=>'rank/world/profiles/'+chunk+'.json',
                    r=>r[metric]===value&&(region==='world'||r.country===region),signal);
                rows.push(...matches.map(r=>[r.login,r.country,value,Boolean(r.bot),r.metrics_at,r.status]));
            }
            base+=count;
            if(base>=stop)break;
        }
    }
    if(stop<=positive||!info.zero_count){
        if(rows.length!==stop-offset)throw new Error('Incomplete ranking page');
        return rows;
    }
    const begin=Math.max(0,offset-positive), end=stop-positive;
    const index=(await cached('rank/'+region+'/zero-index.json',signal))[metric];
    if(info.zero_from_profiles){
        const zeros=await indexedRows(index,begin,end,
            chunk=>'rank/world/profiles/'+chunk+'.json',
            row=>row[metric]===0&&(region==='world'||row.country===region),signal);
        rows.push(...zeros.map(r=>[r.login,r.country,0,Boolean(r.bot),r.metrics_at,r.status]));
        if(rows.length!==stop-offset)throw new Error('Incomplete ranking page');
        return rows;
    }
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

// Locate a known account in the existing ordered rank stream. No extra
// per-account rank index, API call, or linear scan is needed.
function compareRank(row,login,value){
    if(row[2]!==value)return row[2]>value?-1:1;
    const a=row[0].toLowerCase(),b=login.toLowerCase();
    return a===b?0:(a<b?-1:1);
}
async function locateRank(region,metric,profile,signal){
    const info=manifest.regions[region]?.metrics?.[metric],value=profile[metric];
    if(!info||!info.count||!Number.isSafeInteger(value)||value<0||
       (region!=='world'&&profile.country!==region))return null;
    const blockSize=manifest.chunk_size||manifest.page_size;
    // Lower-bound search on each logical block's last record. Shared zero
    // tails and sparse country streams use the same rankingRows abstraction.
    let lo=0,hi=Math.ceil(info.count/blockSize);
    while(lo<hi){
        const mid=Math.floor((lo+hi)/2),last=Math.min(info.count,(mid+1)*blockSize)-1;
        const [row]=await rankingRows(region,metric,info,last,1,signal);
        if(!row)throw new Error('Incomplete rank search block');
        if(compareRank(row,profile.login,value)<0)lo=mid+1;
        else hi=mid;
    }
    const offset=lo*blockSize;
    if(offset>=info.count)return null;
    const rows=await rankingRows(region,metric,info,offset,Math.min(blockSize,info.count-offset),signal);
    let left=0,right=rows.length;
    while(left<right){
        const mid=Math.floor((left+right)/2);
        if(compareRank(rows[mid],profile.login,value)<0)left=mid+1;
        else right=mid;
    }
    if(left>=rows.length||compareRank(rows[left],profile.login,value)!==0)return null;
    const rank=offset+left+1;
    return {rank,page:Math.ceil(rank/manifest.page_size)};
}
function countryUrl(code){
    return new URL(code==='world'?'./':code.toLowerCase()+'/',siteRoot);
}
// Changing region must navigate to the same static document as a
// country link, rather than only replacing the current ranking.
function navigateRegion(){
    location.assign(countryUrl($('region').value).href);
}
function profileUrl(login,region='world',metric=null,page=1){
    const url=countryUrl(region);
    if(metric)url.searchParams.set('metric',metric);
    if(page>1)url.searchParams.set('page',String(page));
    url.searchParams.set('user',login.toLowerCase());
    url.hash='profile';
    return url;
}
function routeState(){
    const url=new URL(location.href);
    const relative=url.pathname.startsWith(siteRoot.pathname)?url.pathname.slice(siteRoot.pathname.length):'';
    const path=relative.match(/^(?:country\/)?([a-z]{2})(?:\/index\.html|\/)?$/i);
    const candidate=path?path[1].toUpperCase():((url.searchParams.get('country')||'world').replace(/^[a-z]{2}$/,x=>x.toUpperCase()));
    return {region:/^(?:[A-Z]{2}|world)$/.test(candidate)?candidate:'world',
        metric:url.searchParams.get('metric'),page:Math.max(1,Number.parseInt(url.searchParams.get('page'),10)||1)};
}
// All regional account counts come from the same manifest ranking counts.
// Archive hours describe shared source coverage, not a country's activity.
function regionSummary(data,code){
    const region=data.regions[code];
    const events=region?.metrics?.events;
    const world=code==='world';
    const total=world?Number(data.accounts):Number(events?.count??0);
    const known=world?Number(data.metrics_known):Number(region?.metrics?.commits?.count??0);
    const active=events?.positive_count??(events?.zero_count!==undefined?total-events.zero_count:null);
    return {
        label:world?'Worldwide':region?.name??code,
        total,known,pending:Math.max(0,total-known),
        active:total===0?0:active,
        sampled:total?known/total*100:0,
        world
    };
}
function renderSummary(code){
    const summary=regionSummary(manifest,code);
    $('summary').setAttribute('aria-label',summary.label+' summary');
    $('accounts').textContent=number(summary.total);
    $('known').textContent=number(summary.known);
    let coverage;
    if(summary.world){
        const hours=manifest.archive.reduce((n,s)=>n+Number(s.hours),0);
        $('activity-label').textContent='Archive hours processed';
        $('hours').textContent=number(hours);
        const sources=manifest.archive.map(s=>s.source+': '+number(s.hours)+'h').join(' / ');
        coverage='Partial worldwide index · '+number(summary.pending)+' accounts awaiting GitHub metrics · '+number(hours)+' archive hours processed ('+sources+'; source gaps possible).';
        if(manifest.countries_resolved!==undefined)coverage+=' '+number(manifest.profiles_checked)+' locations checked; '+number(manifest.countries_resolved??0)+' accounts assigned a country.';
        const weak=manifest.archive_quality?.legacy_hours_after_mirror_start;
        if(weak)coverage+=' '+weak+' older low-fidelity hours await source verification.';
        const quality=manifest.archive_quality;
        if(quality?.volume_anomaly_hours)coverage+=' '+number(quality.volume_anomaly_hours)+' source hours flagged for volume review (not discarded).';
        if(quality?.adjacent_sample_pairs)coverage+=' Cross-hour sample audit: '+number(quality.adjacent_sample_pairs)+' adjacent pairs, '+number(quality.adjacent_sample_matches||0)+' matching sampled fingerprints; not an exact deduplication.';
        const reviewPending=manifest.archive_quality?.review_hours_pending;
        if(reviewPending)coverage+=' Review counts are partial: '+number(reviewPending)+' processed hours await one-time correction.';
    }else{
        $('activity-label').textContent='Accounts with observed activity';
        $('hours').textContent=summary.active===null?'—':number(summary.active);
        coverage=summary.label+' · '+number(summary.pending)+' accounts awaiting GitHub metrics.';
        if(summary.total)coverage+=' '+summary.sampled.toLocaleString(undefined,{maximumFractionDigits:2})+'% of indexed accounts have annual GitHub metrics.';
        else coverage+=' No accounts assigned to this region yet.';
        coverage+=' Regional counts use resolved profile locations, not event locations or citizenship. Source coverage is shared and incomplete; missing activity is not proof of inactivity.';
        if(manifest.archive_quality?.review_hours_pending)coverage+=' Review counts remain partial while the shared sources are corrected.';
    }
    if(manifest.window_end_exclusive){
        coverage+=' UTC window: '+manifest.window_start+' through '+manifest.window_end+' (exclusive).';
        if(summary.world)coverage+=' '+number(manifest.current_day_hours||0)+' current-day archive hours staged for the next UTC day.';
    }
    const estimate=manifest.geo_estimates?.[code];
    if(!summary.world&&Number.isSafeInteger(estimate?.candidates)){
        coverage+=' GitHub location search: '+number(estimate.candidates)+' candidate accounts (not a verified country total; '+number(estimate.terms)+' terms; checked '+estimate.checked_at+').';
    }
    const freshness=manifest.regions[code]?.freshness;
    if(freshness?.known){
        coverage+=' '+number(freshness.within_7_days)+' of '+number(freshness.known)+' official samples end within the last 7 days; '+number(freshness.due)+' due for refresh under the activity-based policy.';
    }
    $('coverage').textContent=coverage+' Generated '+manifest.generated_at+'.';
}
function applyRoute(){
    const state=routeState();
    if(!manifest.regions[state.region]){
        // Static country pages exist even when no account was resolved there.
        manifest.regions[state.region]={name:document.querySelector('meta[name="atlas-country"]')?.content===state.region?document.title.split(' · ')[0]:state.region,metrics:Object.fromEntries(Object.keys(manifest.metrics).map(k=>[k,{count:0,pages:0,chunks:0}]))};
        option($('region'),state.region,manifest.regions[state.region].name);
    }
    $('region').value=state.region;
    $('metric').value=Object.prototype.hasOwnProperty.call(manifest.metrics,state.metric)?state.metric:(manifest.regions[state.region].metrics.commits?.count?'commits':'events');
    $('page').value=state.page;
    const label=state.region==='world'?'Worldwide':manifest.regions[state.region].name;
    document.title=label+' · CommitAtlas';
    const heading=document.querySelector('.intro h1');if(heading)heading.textContent=label+' — GitHub activity rankings';
    renderSummary(state.region);
}
function saveRoute(){
    const region=$('region').value;
    const url=countryUrl(region);
    url.searchParams.set('metric',$('metric').value);
    if(Number($('page').value)>1)url.searchParams.set('page',$('page').value);
    const selected=new URL(location.href).searchParams.get('user');
    if(selected&&/^[a-z0-9_-]+(?:\[bot\])?$/i.test(selected))url.searchParams.set('user',selected.toLowerCase());
    if(url.href!==location.href)history.pushState(null,'',url);
    document.title=(region==='world'?'Worldwide':manifest.regions[region].name)+' · CommitAtlas';
    const heading=document.querySelector('.intro h1');if(heading)heading.textContent=(region==='world'?'Worldwide':manifest.regions[region].name)+' — GitHub activity rankings';
}
async function render(updateRoute=false) {
    const seq=++sequence;
    rankingRequest?.abort();
    rankingRequest=new AbortController();
    const region=$('region').value, metric=$('metric').value;
    const info=manifest.regions[region].metrics[metric];
    const max=Math.max(1,info.pages);
    const page=Math.max(1,Math.min(max,parseInt($('page').value,10)||1));
    $('page').value=page;
    $('page').max=max;
    if(updateRoute)saveRoute();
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
            const details=el('a','Details','profile-link');
            details.href=profileUrl(login,region,metric,page).href;
            details.setAttribute('aria-label','CommitAtlas profile for '+login);
            user.append(details);
            if(bot) user.append(el('span',' · bot','tag'));
            const cell=el('td'),countryLink=el('a',country==='ZZ'?'Unknown':country);
            countryLink.href=countryUrl(country).href;
            cell.append(countryLink);
            tr.append(user,cell,el('td',number(value)));
            tr.append(el('td',sampled?sampled.slice(0,10)+(status==='retry'?' · retry pending':''):'Pending'));
            $('rows').append(tr);
        }
        const total=manifest.regions[region].metrics.events.count;
        $('ranking-status').textContent=number(info.count)+' accounts with this metric; '+number(total-info.count)+' pending. Page '+page+' of '+max+'. Counts are samples, not a complete GitHub census.';
    } catch(error) {
        if(seq===sequence) $('ranking-status').textContent='Unable to load this page. '+error.message;
    }
}
async function showProfile(name,updateUrl=false){
    name=name.trim().toLowerCase();
    $('login').value=name;
    const seq=++lookupSequence;
    lookupRequest?.abort();
    lookupRequest=new AbortController();
    const signal=lookupRequest.signal;
    const target=$('profile');
    if(!manifest){target.replaceChildren(el('p','Dataset not loaded yet.'));return;}
    target.replaceChildren(el('p','Looking up '+name+'…'));
    if(!/^[a-z0-9_-]+(?:\[bot\])?$/.test(name)) {target.replaceChildren(el('p','Invalid GitHub login.'));return;}
    if(updateUrl){
        const url=profileUrl(name,$('region').value,$('metric').value,Number($('page').value)||1);
        if(url.href!==location.href)history.pushState(null,'',url);
    }
    try {
        const rows=await lookupProfiles(name,signal);
        if(seq!==lookupSequence||$('login').value.trim().toLowerCase()!==name)return;
        if(!rows.length){target.replaceChildren(el('p','Not discovered in this snapshot. This is not evidence of zero activity.'));return;}
        target.replaceChildren();
        if(rows.length>1)target.append(el('p','Multiple recorded accounts share this login. The identities are listed separately.'));
        for(const row of rows){
            const title=el('h3');title.append(account(row.login,row.id,rows.length===1));
            const grid=el('div',undefined,'profile-grid');
            for(const [metric,label] of Object.entries(manifest.metrics)){
                const cell=el('div',label);cell.append(el('strong',row[metric]===null?'Pending':number(row[metric])));grid.append(cell);
            }
            target.append(title,el('p','GitHub ID: '+row.id+' · Country: '+(row.country==='ZZ'?'Unknown':row.country)+' · GitHub sample: '+(row.metrics_at||'Pending')+' · Window: '+(row.window_start||'Unknown')+' — '+(row.window_end||'Unknown')),grid);
            if(rows.length===1){
                const controls=el('div',undefined,'profile-position');
                const metricSelect=el('select');
                metricSelect.setAttribute('aria-label','Ranking metric');
                for(const [metric,label] of Object.entries(manifest.metrics))if(Number.isSafeInteger(row[metric]))option(metricSelect,metric,label);
                if(Number.isSafeInteger(row[$('metric').value]))metricSelect.value=$('metric').value;
                const result=el('p');
                result.setAttribute('role','status');
                for(const region of [...new Set(['world',row.country])]){
                    if(!manifest.regions[region])continue;
                    const button=el('button','Find '+(region==='world'?'worldwide':region)+' rank');
                    button.type='button';
                    button.addEventListener('click',async()=>{
                        const chosen=metricSelect.value;
                        if(!chosen)return;
                        button.disabled=true;result.textContent='Finding position…';
                        try{
                            const found=await locateRank(region,chosen,row,signal);
                            if(signal.aborted)return;
                            result.replaceChildren();
                            if(!found){result.textContent='No position in this snapshot.';return;}
                            const label=(manifest.regions[region]?.name||region)+' · '+manifest.metrics[chosen];
                            const link=el('a',label+': #'+number(found.rank)+' (page '+number(found.page)+')');
                            const url=profileUrl(row.login,region,chosen,found.page);
                            url.hash='ranking-status';
                            link.href=url.href;
                            result.append(link,el('span',' · Position among indexed accounts with this metric, not a global census.'));
                        }catch(error){if(!signal.aborted)result.textContent='Position unavailable: '+error.message;}
                        finally{button.disabled=false;}
                    });
                    controls.append(button);
                }
                controls.prepend(metricSelect);
                target.append(controls,result);
            }
        }
    }catch(error){
        if(seq===lookupSequence&&!signal.aborted&&$('login').value.trim().toLowerCase()===name)target.replaceChildren(el('p','Lookup unavailable: '+error.message,'error'));
    }
}
function profileFromRoute(){
    const name=new URL(location.href).searchParams.get('user');
    if(name&&name.length<=80){showProfile(name);return;}
    ++lookupSequence;lookupRequest?.abort();$('login').value='';$('profile').replaceChildren();
}
$('lookup').addEventListener('submit',event=>{
    event.preventDefault();showProfile($('login').value,true);
});
async function init() {
    try{
        manifest=await get('manifest.json');
        $('region').replaceChildren();for(const [code,region] of Object.entries(manifest.regions))option($('region'),code,region.name);
        $('metric').replaceChildren();for(const [key,label] of Object.entries(manifest.metrics))option($('metric'),key,label);
        applyRoute();
        $('region').addEventListener('change',navigateRegion);
        $('metric').addEventListener('change',()=>{$('page').value=1;render(true);});
        $('prev').addEventListener('click',()=>{$('page').value=Number($('page').value)-1;render(true);});
        $('next').addEventListener('click',()=>{$('page').value=Number($('page').value)+1;render(true);});
        $('go').addEventListener('click',()=>render(true));
        $('page').addEventListener('keydown',e=>{if(e.key==='Enter')render(true);});
        window.addEventListener('popstate',()=>{applyRoute();render();profileFromRoute();});
        profileFromRoute();
        await render();
    }catch(error){$('coverage').textContent='Dataset unavailable. '+error.message;}
}
init();
