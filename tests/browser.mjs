import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import {createHash,webcrypto} from 'node:crypto';
import {gzipSync} from 'node:zlib';

const plain=await fs.readFile(new URL('../source/assets/site.js',import.meta.url),'utf8');
const end=plain.indexOf("$('lookup').addEventListener");
assert.ok(end>0);
const program=plain.slice(0,end)+'\nthis.setManifest=m=>{manifest=m;chunkCache.clear();catalogCache.clear();};this.api={get,cached,profileRows,rankingRows,versionGroup,lookupProfiles,decodeRanks,decodeProfiles,countryUrl,routeState,navigateRegion,account,regionSummary,renderSummary,decodeRankOrdinals,decodeRankReferences,decodeRankCounts,locateRank,profileUrl,compareRank};';
const encode=value=>Buffer.from(JSON.stringify(value));
const hash=bytes=>createHash('sha256').update(bytes).digest('hex').slice(0,32);
const payloads=new Map();
const requests=[];
const catalog={'128.json':hash(encode([['alice','ZZ',5,false,null,'pending']]))};
const m={
    schema:6,compression:'gzip',version_block_size:128,generated_at:'first',
    profile_encoding:'sparse-columns-v1',
    profile_defaults:{country:'ZZ',commits:null,events:0,metrics_at:null},
    page_size:200,chunk_size:1000,zero_masks:{events:16},
    asset_versions:{
        'rank/world/events/0':hash(encode(catalog)),
        'users/a':{'abc.json':hash(encode([[1,2,3,4,5],['Alice','Bob','alice','bot[bot]','other'],{country:{s:[2,'BR']},commits:{s:[1,0]},events:[0,1,2,3,4]}]))}
    }
};
payloads.set('/data/versions/rank/world/events/0.json.gz',gzipSync(encode(catalog)));
payloads.set('/data/rank/world/events/128.json.gz',gzipSync(encode([['alice','ZZ',5,false,null,'pending']])));
payloads.set('/data/users/abc.json.gz',gzipSync(encode([[1,2,3,4,5],['Alice','Bob','alice','bot[bot]','other'],{country:{s:[2,'BR']},commits:{s:[1,0]},events:[0,1,2,3,4]}])));
let corrupt=false,transparent=false;
const ctx=vm.createContext({
    URL,Response,Blob,TextDecoder,DecompressionStream,DOMException,Uint8Array,atob,crypto:webcrypto,
    location:{href:'https://test.invalid/br/?metric=commits&page=2'},
    document:{currentScript:{src:'https://test.invalid/assets/site.js?v=123'},querySelector:()=>null},
    fetch:async (u,opts)=>{
        const url=new URL(u);requests.push({url:url.href,cache:opts.cache});
        if(!payloads.has(url.pathname))return new Response('',{status:404});
        let bytes=payloads.get(url.pathname);
        if(corrupt&&url.pathname.includes('users/'))bytes=gzipSync(encode({unexpected:true}));
        if(transparent&&url.pathname.startsWith('/data/rank/world/events/'))bytes=encode([['alice','ZZ',5,false,null,'pending']]);
        return new Response(bytes);
    }
});
vm.runInContext(program,ctx);
ctx.setManifest(m);
const {get,cached,profileRows,rankingRows,versionGroup}=ctx.api;
assert.equal(versionGroup('rank/world/events/128.json'),'rank/world/events/0');
assert.equal(versionGroup('rank/world/events/129.json'),'rank/world/events/1');
assert.equal(versionGroup('users/abcd.json'),'users/ab');
const rows=await get('rank/world/events/128.json');
assert.equal(rows[0][0],'alice');
assert.equal(requests.length,2);
assert.ok(requests.every(r=>r.cache==='force-cache'));
const firstUrl=requests.at(-1).url;
ctx.setManifest({...m,generated_at:'second'});
transparent=true;
await get('rank/world/events/128.json');
assert.equal(requests.at(-1).url,firstUrl,'Identical asset URL across publication timestamps');
assert.equal(requests.at(-1).cache,'force-cache');
const shard=await cached('users/abc.json');
const matches=profileRows(shard,'alice');
assert.equal(matches.length,2);
assert.equal(matches[0].id,1);
assert.equal(matches[0].commits,0);
assert.equal(matches[1].commits,null);
assert.equal(matches[1].events,2);
assert.equal(profileRows(shard,'bob')[0].country,'BR');
assert.equal(profileRows(shard,'bot[bot]')[0].events,3);
assert.equal(profileRows(shard,'other')[0].country,'ZZ');
const before=requests.length;
await cached('users/abc.json');
assert.equal(requests.length,before,'Repeated profile searches reuse bounded in-memory cache');
await assert.rejects(get('users/abd.json'),/HTTP 404/);
assert.equal(requests.length,before,'Absent shard not fetched');
corrupt=true;
await assert.rejects(get('users/abc.json'),/Dataset version changed/);
assert.equal(requests.at(-1).cache,'reload','Hash mismatch retries origin once');
corrupt=false;
payloads.delete('/data/users/abc.json.gz');
await assert.rejects(get('users/abc.json'),/Dataset version changed/);
ctx.setManifest({schema:5,compression:'gzip',generated_at:'old'});
payloads.set('/data/users/abc.json.gz',gzipSync(encode([{id:1,login:'Alice',commits:0}])));
assert.equal(profileRows(await get('users/abc.json'),'alice')[0].commits,0);
assert.ok(requests.at(-1).url.endsWith('?v=old'),'Legacy data remains readable');
const schema7={schema:7,compression:'gzip',generated_at:'schema7',profile_encoding:'ordered-columns-v1',
 profile_defaults:{country:'ZZ',commits:null,events:0,bot:0,metrics_at:null,status:'pending'},page_size:2,chunk_size:1000,zero_masks:{events:16}};
ctx.setManifest(schema7);
transparent=false;
payloads.set('/data/rank/world/profile-index.json.gz',gzipSync(encode(['alice','zulu'])));
payloads.set('/data/rank/world/profiles/1.json.gz',gzipSync(encode([[10,11],['aaa','Alice'],{events:[1,0]}])));
payloads.set('/data/rank/world/profiles/2.json.gz',gzipSync(encode([[12,13,14],['alice','beta','zulu'],{country:{s:[1,'BR']},commits:{s:[1,0]},events:[0,0,2]}])));
payloads.set('/data/rank/world/events/1.json.gz',gzipSync(encode([['zulu','aaa'],[2,1],{}])));
payloads.set('/data/rank/world/zero-index.json.gz',gzipSync(encode({events:[[1,1],[2,3]]})));
const repeated=await ctx.api.lookupProfiles('alice');
assert.equal(repeated.length,2,'Duplicate case-insensitive login across block boundary retained');
assert.equal(repeated[0].id,11);
assert.equal(repeated[1].id,12);
assert.equal(repeated[1].commits,0);
assert.equal(repeated[0].commits,null);
assert.equal((await ctx.api.lookupProfiles('missing')).length,0);
const info={count:5,positive_count:2,zero_count:3,zero_from_profiles:true};
const page=await rankingRows('world','events',info,1,3);
assert.equal(JSON.stringify(page.map(row=>[row[0],row[2]])),JSON.stringify([['aaa',1],['Alice',0],['alice',0]]));
console.log('Browser tests passed: sparse profiles, version catalogs, stable cache, gzip, mismatch rejection, legacy compatibility.');

assert.equal(ctx.api.countryUrl('BR').href,'https://test.invalid/br/');
assert.equal(ctx.api.countryUrl('GB').href,'https://test.invalid/gb/');
assert.equal(ctx.api.countryUrl('world').href,'https://test.invalid/');
assert.equal(ctx.api.routeState().region,'BR');
assert.equal(ctx.api.routeState().metric,'commits');
assert.equal(ctx.api.routeState().page,2);
ctx.location.href='https://test.invalid/country/us/?metric=events';
assert.equal(ctx.api.routeState().region,'US');
ctx.location.href='https://test.invalid/gb/index.html';
assert.equal(ctx.api.routeState().region,'GB');
ctx.location.href='https://test.invalid/countries/';
assert.equal(ctx.api.routeState().region,'world');
console.log('Direct country routes and legacy route parsing passed.');

const regionSelect={value:'BR'};
const visited=[];
ctx.document.getElementById=id=>id==='region'?regionSelect:null;
ctx.location.assign=url=>visited.push(url);
for(const code of ['BR','GB','ZZ','world']){
    regionSelect.value=code;
    ctx.api.navigateRegion();
    assert.equal(visited.at(-1),ctx.api.countryUrl(code).href,'Region selection must navigate to the same URL as a country link');
}
assert.equal(visited.length,4);
console.log('Region selector performs actual page navigation for country, unknown and worldwide routes.');

ctx.document.createElement=tag=>({
    tag,children:[],attributes:{},events:{},
    append(...nodes){for(const node of nodes){node.parent=this;this.children.push(node);}},
    setAttribute(key,value){this.attributes[key]=value;},
    addEventListener(key,handler){this.events[key]=handler;},
    remove(){this.parent.children=this.parent.children.filter(node=>node!==this);}
});
const ranked=ctx.api.account('octocat');
assert.equal(ranked.href,'https://github.com/octocat');
assert.equal(ranked.children[1].textContent,'octocat');
const avatar=ranked.children[0],img=avatar.children[1];
assert.equal(avatar.attributes['aria-hidden'],'true');
assert.equal(img.src,'https://avatars.githubusercontent.com/octocat?s=64&v=4');
assert.equal(img.loading,'lazy');
assert.equal(img.decoding,'async');
assert.equal(img.referrerPolicy,'no-referrer');
assert.equal(img.width,32);
assert.equal(img.height,32);
assert.equal(img.alt,'');
img.events.error();
assert.equal(avatar.children.length,1,'Failed avatar retains local initials');
assert.equal(avatar.children[0].textContent,'O');
const profile=ctx.api.account('renamed',583231,false);
assert.equal(profile.tag,'span','Ambiguous logins must not link to an unverified profile');
assert.equal(profile.children[0].children[1].src,'https://avatars.githubusercontent.com/u/583231?s=64&v=4');
assert.equal(ctx.api.account('invalid/path').children[0].children.length,1,'Invalid avatar path must use local fallback');
console.log('Avatar tests passed: lazy CDN loading, numeric profile identity, accessibility, and fallback.');

const regionFixture={
    accounts:1000,metrics_known:400,profiles_checked:800,countries_resolved:100,
    archive:[{source:'gharchive',hours:3000}],generated_at:'fixture',
    geo_estimates:{BR:{candidates:645565,terms:129,checked_at:'2026-12-07T21:33:42Z'}},
    window_start:'2025-12-06',window_end:'2026-12-06',window_end_exclusive:true,current_day_hours:12,
    regions:{
        world:{name:'Worldwide',metrics:{events:{count:1000,positive_count:700},commits:{count:400}}},
        BR:{name:'Brazil',freshness:{known:21,within_7_days:13,due:5},metrics:{events:{count:60,positive_count:42},commits:{count:21}}},
        GB:{name:'United Kingdom',metrics:{events:{count:40,zero_count:10},commits:{count:15}}},
        ZZ:{name:'Unknown / unresolved location',metrics:{events:{count:900,positive_count:628},commits:{count:364}}},
        PT:{name:'Portugal',metrics:{events:{count:0},commits:{count:0}}}
    }
};
ctx.setManifest(regionFixture);
const elements=Object.fromEntries(['summary','accounts','known','hours','activity-label','coverage'].map(id=>[id,{textContent:'',setAttribute(key,value){this[key]=value;}}]));
ctx.document.getElementById=id=>elements[id];
const {regionSummary,renderSummary}=ctx.api;
renderSummary('BR');
assert.equal(elements.summary['aria-label'],'Brazil summary');
assert.equal(elements.accounts.textContent,'60');
assert.equal(elements.known.textContent,'21');
assert.equal(elements.hours.textContent,'42');
assert.equal(elements['activity-label'].textContent,'Accounts with observed activity');
assert.ok(elements.coverage.textContent.includes('39 accounts awaiting'));
assert.ok(elements.coverage.textContent.includes('35%'));
assert.ok(elements.coverage.textContent.includes('13 of 21 official samples'));
assert.ok(elements.coverage.textContent.includes('5 due for refresh'));
assert.ok(elements.coverage.textContent.includes((645565).toLocaleString()+' candidate accounts'));
assert.ok(elements.coverage.textContent.includes('not a verified country total'));
assert.ok(!elements.coverage.textContent.includes('3,000 archive hours'));
assert.ok(!elements.coverage.textContent.includes('800 locations checked'));
renderSummary('GB');
assert.equal(elements.accounts.textContent,'40');
assert.equal(elements.hours.textContent,'30');
renderSummary('PT');
assert.equal(elements.accounts.textContent,'0');
assert.equal(elements.known.textContent,'0');
assert.equal(elements.hours.textContent,'0');
assert.ok(elements.coverage.textContent.includes('No accounts assigned'));
assert.equal(regionSummary(regionFixture,'ZZ').total,900);
assert.equal(regionSummary(regionFixture,'XX').total,0);
assert.equal(regionSummary(regionFixture,'world').total,1000);
renderSummary('world');
assert.equal(elements.accounts.textContent,(1000).toLocaleString());
assert.equal(elements.known.textContent,'400');
assert.equal(elements.hours.textContent,(3000).toLocaleString());
assert.equal(elements['activity-label'].textContent,'Archive hours processed');
assert.ok(!elements.coverage.textContent.includes('candidate accounts'));
console.log('Regional summary tests passed: local totals, pending/fresh coverage context, empty and unresolved regions, global-only archive coverage.');

ctx.setManifest({...schema7,schema:8,accounts:5,profile_chunk_size:2,chunk_size:1000});
const ref={r:Buffer.from([0,4,1]).toString('base64'),n:3};
assert.equal(JSON.stringify(ctx.api.decodeRankOrdinals(ref)),JSON.stringify([0,2,1]));
const referenced=await ctx.api.decodeRankReferences(ref,'events');
assert.equal(JSON.stringify(referenced.map(r=>[r[0],r[2]])),JSON.stringify([['aaa',1],['alice',0],['Alice',0]]));
assert.equal(JSON.stringify(ctx.api.decodeRankCounts({runs:[5,2,0,3]},5)),JSON.stringify([5,5,0,0,0]));
assert.throws(()=>ctx.api.decodeRankCounts({runs:[1,6]},5),/Invalid rank count run/);
assert.throws(()=>ctx.api.decodeRankOrdinals({r:Buffer.from([20]).toString('base64'),n:1}),/out of range/);
console.log('Hybrid rank references and run-length vectors passed.');

ctx.setManifest({...schema7,chunk_size:2,page_size:2,regions:{
  world:{name:'Worldwide',metrics:{events:{count:5,positive_count:2,zero_count:3,zero_from_profiles:true}}}
}});
const rank=await ctx.api.locateRank('world','events',{login:'aaa',events:1,country:'ZZ'});
assert.equal(rank.rank,2);assert.equal(rank.page,1);
const zero=await ctx.api.locateRank('world','events',{login:'beta',events:0,country:'ZZ'});
assert.equal(zero.rank,5);assert.equal(zero.page,3);
assert.equal(await ctx.api.locateRank('world','events',{login:'not-found',events:0,country:'ZZ'}),null);
assert.equal(await ctx.api.locateRank('world','events',{login:'aaa',events:null,country:'ZZ'}),null);
assert.equal(await ctx.api.locateRank('BR','events',{login:'aaa',events:1,country:'ZZ'}),null);
assert.equal(ctx.api.profileUrl('Alice','BR','commits',3).href,'https://test.invalid/br/?metric=commits&page=3&user=alice#profile');
console.log('Rank locator searches shared ordered streams including zero values; shareable profile URLs passed.');

const packed=Buffer.alloc(20);
[10,11,12,13,4294967295].forEach((id,i)=>packed.writeUInt32LE(id,i*4));
ctx.setManifest({...schema7,schema:9,accounts:5,profile_chunk_size:3,chunk_size:2});
const packedFixture=Buffer.alloc(12);
[10,11,4294967295].forEach((id,i)=>packedFixture.writeUInt32LE(id,i*4));
const decoded=ctx.api.decodeProfiles([{u32:packedFixture.toString('base64'),n:3},['aaa','bbb','ccc'],{}]);
assert.equal(JSON.stringify(decoded.map(r=>r.id)),JSON.stringify([10,11,4294967295]));
assert.throws(()=>ctx.api.decodeProfiles([{u32:'AA==',n:1},['aaa'],{}]),/Invalid packed profile ID length/);
payloads.set('/data/rank/world/profiles/1.json.gz',gzipSync(encode([[10,11,12],['aaa','Alice','alice'],{events:[1,2,0]}])));
payloads.set('/data/rank/world/profiles/2.json.gz',gzipSync(encode([[13,14],['beta','zulu'],{events:[0,2]}])));
payloads.set('/data/rank/world/events_ties/2.json.gz',gzipSync(encode([[1,1],[2,2]])));
payloads.set('/data/rank/world/events_ties/1.json.gz',gzipSync(encode([[1,1]])));
payloads.set('/data/rank/world/zero-index.json.gz',gzipSync(encode({events:[[1,1],[2,2]]})));
const shared={count:5,positive_count:3,materialized_count:0,shared_values:[[2,2],[1,1]],zero_count:2,zero_from_profiles:true};
const mixed=await rankingRows('world','events',shared,1,4);
assert.equal(JSON.stringify(mixed.map(r=>[r[0],r[2]])),JSON.stringify([['zulu',2],['aaa',1],['alice',0],['beta',0]]));
console.log('Packed IDs and dense positive tie pagination verified across profile blocks and zero tail.');
