function c(t,l=300){let e=null;const n=function(...u){e&&clearTimeout(e),e=setTimeout(()=>{e=null,t.apply(this,u)},l)};return n.cancel=()=>{e&&(clearTimeout(e),e=null)},n}export{c as d};
