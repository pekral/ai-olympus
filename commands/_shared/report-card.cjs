'use strict';

// The publisher supplies fixed labels, validated counts and a hexadecimal revision.
module.exports = function card({sha, demo, verdict, results, metrics}) {
  const navy = '#122941', muted = '#4c6078', teal = '#00786c';
  const parts = [];
  function box(x,y,w,h,fill,r=10) {
    parts.push(`<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="${r}" fill="${fill}"/>`);
  }
  function text(x,y,value,font=17,color=navy,weight=500,anchor='start') {
    parts.push(`<text x="${x}" y="${y}" fill="${color}" font-size="${font}" font-weight="${weight}" text-anchor="${anchor}">${value}</text>`);
  }
  box(0,0,640,136,navy,0);
  text(28,34,'AI OLYMPUS   /   '+(demo ? 'SAMPLE DATA' : 'VERIFICATION'),15,'#71e7cf',700);
  text(28,78,verdict,33,'white',700);
  text(28,110,'Commit  '+sha.slice(0,12),17,'#cbdaed');
  const passed = results.filter(([,state]) => state==='passed').length;
  text(612,78,passed+' / '+results.length,32,'white',700,'end');
  text(612,110,'checks passed',16,'#cbdaed',500,'end');
  results.forEach(([key,state],i)=>{
    const y = 160+i*65;
    const color = state==='passed'?teal:state==='failed'?'#b32c3e':muted;
    box(24,y,592,56,'white');
    box(42,y+19,6,18,color,3);
    text(64,y+35,key,20,navy,600);
    text(594,y+35,state[0].toUpperCase()+state.slice(1),19,color,700,'end');
  });
  const height = 500 + metrics.length*36;
  metrics.forEach(([key,value],i)=>{
    text(38,510+i*36,key,18,muted);
    text(600,510+i*36,value,18,navy,700,'end');
  });
  return `<svg xmlns="http://www.w3.org/2000/svg" width="640" height="${height}" viewBox="0 0 640 ${height}" font-family="Arial, sans-serif"><rect width="100%" height="100%" fill="#f1f5fa"/>${parts.join('')}</svg>`;
};
