const menu = document.querySelector('#site-menu');
const trigger = document.querySelector('.site-menu-btn');
const drawer = document.querySelector('#sidebar');
const toggle = document.querySelector('[data-sidebar-toggle]');
const wide = matchMedia('(min-width:1024px)');
function showMenu(open) {
    if (!menu || !trigger) return;
    menu.hidden = !open;
    trigger.setAttribute('aria-expanded', String(open));
}
trigger?.addEventListener('click', () => showMenu(menu.hidden));
document.addEventListener('click', e => {
    if (!trigger?.contains(e.target)) showMenu(false);
});
function syncDrawer() {
    if (!drawer || !toggle) return;
    const open = !wide.matches && !drawer.classList.contains('-translate-x-full');
    toggle.setAttribute('aria-expanded', String(open));
    drawer.inert = !wide.matches && !open;
    if (open) drawer.querySelector('.drawer-close')?.focus();
    else if (!wide.matches && drawer.contains(document.activeElement)) toggle.focus();
}
if (drawer) {
    new MutationObserver(syncDrawer).observe(drawer, {attributes:true, attributeFilter:['class']});
    syncDrawer();
}
function resetNavigation(){
    showMenu(false);
    drawer?.classList.add('-translate-x-full');
    document.getElementById('backdrop')?.classList.add('hidden');
    syncDrawer();
}
wide.addEventListener('change', resetNavigation);
document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    if (menu && !menu.hidden) trigger.focus();
    if (toggle?.getAttribute('aria-expanded') === 'true') toggle.focus();
    resetNavigation();
});
for (const table of document.querySelectorAll('table')) {
    if (['auto','scroll'].includes(getComputedStyle(table.parentElement).overflowX)) continue;
    const wrap = document.createElement('div');
    wrap.className = 'ui-table-scroll';
    table.before(wrap);
    wrap.append(table);
}
// Plain HTTP LAN origins may have no Clipboard API. Offer manual selection.
document.addEventListener('click', event => {
    const button = event.target.closest('[data-copy]');
    if (!button || navigator.clipboard?.writeText) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    const dialog = document.createElement('dialog');
    dialog.className = 'manual-copy';
    const label = document.createElement('label');
    label.textContent = 'Select and copy this value';
    const field = document.createElement('textarea');
    field.readOnly = true;
    field.value = button.dataset.copy;
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn btn-primary';
    close.textContent = 'Done';
    close.onclick = () => dialog.close();
    dialog.onclose = () => { dialog.remove(); button.focus(); };
    label.append(field);
    dialog.append(label, close);
    document.body.append(dialog);
    dialog.showModal();
    field.focus();
    field.select();
},true);
