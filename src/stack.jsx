import React from 'react';
import {createRoot} from 'react-dom/client';
import {PageFlip} from 'page-flip';
import utilities from './utilities.css?inline';
const style=document.createElement('style');style.textContent=utilities;document.head.append(style);
let root;
export function renderShelf(host,books,open,remove){
  root??=createRoot(host);
  root.render(books.length?books.map(b=><article key={b.id} className="min-w-0">
    <button className="openbook" onClick={()=>open(b)}><img className="cover" src={b.cover} alt=""/><h3>{b.title}</h3></button>
    <div className="metadata">{b.category}</div>
    {!b.demo&&(
      <div className="card-actions">
        <button className="edit-cover" onClick={()=>window.openCoverModal&&window.openCoverModal(b)}>Ganti Sampul</button>
        <button className="del" onClick={()=>remove(b)}>Hapus</button>
      </div>
    )}
  </article>):<p>Tidak ada buku yang cocok.</p>);
}
export function engine({host,count,images,change,rustle}){
  const wrapper=document.createElement('div');wrapper.className='engine';host.replaceChildren(wrapper);
  const pages=Array.from({length:count},(_,i)=>{
    const sheet=document.createElement('div');sheet.className='sheet';sheet.dataset.page=String(i);
    wrapper.append(sheet);return sheet;
  });
  const width=host.clientWidth,height=host.clientHeight;
  const flip=new PageFlip(wrapper,{width,height,size:'stretch',minWidth:Math.ceil(width*.60),minHeight:100,
    maxWidth:1000,maxHeight:1500,usePortrait:true,autoSize:false,showCover:false,
    maxShadowOpacity:.38,flippingTime:500,mobileScrollSupport:false});
  let current=0;
  const urls=new Map();
  function refresh(){
    for(const [i,img] of images){
      if(!urls.has(i))urls.set(i,img.toDataURL('image/jpeg',.91));
      for(const el of wrapper.querySelectorAll('[data-page="'+i+'"]')){
        el.style.background='white url("'+urls.get(i)+'") center / contain no-repeat';
      }
    }
    for(const i of urls.keys())if(!images.has(i)){
      urls.delete(i);
      for(const el of wrapper.querySelectorAll('[data-page="'+i+'"]'))el.style.background='';
    }
  }
  flip.on('flip',e=>{if(current!==e.data){current=e.data;rustle();change(current)}});
  refresh();flip.loadFromHTML(pages);
  return {refresh,go:dir=>dir>0?flip.flipNext():flip.flipPrev(),dispose:()=>flip.destroy()};
}
