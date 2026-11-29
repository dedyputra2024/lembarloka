// Fold the top sheet about the perpendicular bisector of its moving corner.
function halfPlane(w,h,mid,n) {
  const box=[[0,0],[w,0],[w,h],[0,h]], output=[];
  const side=p=>(p[0]-mid.x)*n.x+(p[1]-mid.y)*n.y;
  box.forEach((a,i)=>{
    const b=box[(i+1)%4], da=side(a),db=side(b);
    if(da>=0) output.push(a);
    if((da>=0)!==(db>=0)) {
      const t=da/(da-db);output.push([a[0]+t*(b[0]-a[0]),a[1]+t*(b[1]-a[1])]);
    }
  });
  return output;
}
function clip(ctx,points){
  ctx.beginPath();points.forEach(([x,y],i)=>i?ctx.lineTo(x,y):ctx.moveTo(x,y));ctx.closePath();ctx.clip();
}
export function fit(ctx,img,w,h) {
  ctx.fillStyle='#fffdf8';ctx.fillRect(0,0,w,h);
  const scale=Math.min(w/img.width,h/img.height);
  ctx.drawImage(img,(w-img.width*scale)/2,(h-img.height*scale)/2,img.width*scale,img.height*scale);
}
export function localEngine({host,count,images,change,rustle,initialIndex=0}) {
  const sheet=document.createElement('canvas');host.replaceChildren(sheet);
  const w=800,h=1100;sheet.width=w;sheet.height=h;const ctx=sheet.getContext('2d');
  let index=initialIndex,drag=null,frame=0,busy=false,alive=true;
  function draw(p=0,dir=1,tilt=0){
    const current=images.get(index);if(!current)return;
    fit(ctx,current,w,h);const other=images.get(index+dir);
    if(!other||p<=0)return;
    const mid={x:dir>0?w*(1-p):w*p,y:h*.78};
    const angle=tilt*Math.sin(Math.PI*p);
    const n={x:dir*Math.cos(angle),y:Math.sin(angle)};
    const region=halfPlane(w,h,mid,n);
    ctx.save();clip(ctx,region);fit(ctx,other,w,h);ctx.restore();
    const reflection=region.map(([x,y])=>{
      const d=2*((x-mid.x)*n.x+(y-mid.y)*n.y);return [x-d*n.x,y-d*n.y];
    });
    ctx.save();clip(ctx,reflection);ctx.fillStyle='#e7e2d7';ctx.fillRect(0,0,w,h);
    const g=ctx.createLinearGradient(mid.x-55*n.x,mid.y-55*n.y,mid.x,mid.y);
    g.addColorStop(0,'#faf6ed');g.addColorStop(.7,'#ddd7ca');g.addColorStop(1,'#a79f91');
    ctx.fillStyle=g;ctx.fillRect(0,0,w,h);ctx.restore();
  }
  function animate(start,end,dir,tilt){
    busy=true;const time=performance.now(), duration=matchMedia('(prefers-reduced-motion: reduce)').matches?1:400;
    function step(now){
      if(!alive)return;
      const t=Math.min(1,(now-time)/duration);draw(start+(end-start)*(1-(1-t)**3),dir,tilt);
      if(t<1)frame=requestAnimationFrame(step);
      else{if(end===1){index+=dir;change(index)}busy=false;draw()}
    }
    if(end===1)rustle();frame=requestAnimationFrame(step);
  }
  function go(dir){
    if(busy||drag||!images.has(index+dir)||index+dir<0||index+dir>=count)return;
    animate(0,1,dir,.22);
  }
  function jump(target){
    if(target<0||target>=count)return;
    index=target;
    busy=false;
    drag=null;
    if(frame)cancelAnimationFrame(frame);
    draw();
  }
  sheet.onpointerdown=e=>{
    if(busy||drag||e.button!==0)return;
    const b=sheet.getBoundingClientRect(), x=(e.clientX-b.left)/b.width,dir=x>.5?1:-1;
    if(!images.has(index+dir))return;
    sheet.setPointerCapture(e.pointerId);drag={id:e.pointerId,x:e.clientX,y:e.clientY,dir,p:0,tilt:.2};
  };
  sheet.onpointermove=e=>{
    if(!drag||drag.id!==e.pointerId)return;
    drag.p=Math.min(.98,Math.max(0,(drag.x-e.clientX)*drag.dir/sheet.clientWidth));
    drag.tilt=Math.max(-.45,Math.min(.45,.18+(e.clientY-drag.y)/sheet.clientHeight));draw(drag.p,drag.dir,drag.tilt);
  };
  function release(e,cancel){
    if(!drag||drag.id!==e.pointerId)return;
    const d=drag;drag=null;const tap=Math.hypot(e.clientX-d.x,e.clientY-d.y)<8;
    animate(d.p,!cancel&&(tap||d.p>.14)?1:0,d.dir,d.tilt);
  }
  sheet.onpointerup=e=>release(e,false);sheet.onpointercancel=e=>release(e,true);
  draw();
  return {
    go,
    jump,
    refresh:()=>{if(!busy&&!drag)draw()},
    dispose:()=>{alive=false;cancelAnimationFrame(frame);sheet.remove()}
  };
}
