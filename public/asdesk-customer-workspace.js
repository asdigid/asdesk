(() => {
'use strict';
const sidebar = document.getElementById('customer-sidebar');
const toggle = document.querySelector('.customer-menu-toggle');
if (!sidebar || !toggle) return;
const close = () => { sidebar.removeAttribute('data-open'); toggle.setAttribute('aria-expanded','false'); };
toggle.addEventListener('click', () => { const open = !sidebar.hasAttribute('data-open'); sidebar.toggleAttribute('data-open',open); toggle.setAttribute('aria-expanded',String(open)); });
document.addEventListener('keydown', e => { if(e.key === 'Escape' && sidebar.hasAttribute('data-open')) {close();toggle.focus();} });
document.addEventListener('click',e => {if(!sidebar.contains(e.target) && !toggle.contains(e.target)) close();});
const links = [...sidebar.querySelectorAll('nav a[href^="#"]')];
const select = () => { const hash = location.hash || links[0]?.hash; links.forEach(link => {if(link.hash === hash) link.setAttribute('aria-current','location'); else link.removeAttribute('aria-current');}); };
links.forEach(link => link.addEventListener('click',close));
window.addEventListener('hashchange',select); select();
})();
