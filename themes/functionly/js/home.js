(() => {
  const menu = document.querySelector('.menu');
  const nav = document.querySelector('#mainnav');
  const close = () => {
    nav.classList.remove('open');
    menu.setAttribute('aria-expanded', 'false');
    nav.querySelectorAll('details').forEach(el => el.open = false);
  };
  menu.addEventListener('click', () => menu.setAttribute('aria-expanded', nav.classList.toggle('open')));
  document.addEventListener('click', e => {
    if (!menu.contains(e.target) && !e.target.closest('summary')) close();
    else nav.querySelectorAll('details').forEach(el => {
      if (!el.contains(e.target)) el.open = false;
    });
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      if (nav.classList.contains('open')) menu.focus();
      else nav.querySelector('details[open] summary')?.focus();
      close();
    }
  });
  const hero = document.querySelector('.hscw-video video');
  hero.addEventListener('error', () => {
    hero.nextElementSibling.hidden = false;
    hero.controls = false;
  });
  if (matchMedia('(min-width: 721px) and (prefers-reduced-motion: no-preference)').matches && !navigator.connection?.saveData)
    hero.play().catch(() => {});
  const dialog = document.querySelector('dialog');
  const movie = dialog.querySelector('video');
  let resume = false;
  document.querySelector('.demo').addEventListener('click', event => {
    if (!dialog.showModal) return;
    event.preventDefault();
    resume = !hero.paused;
    hero.pause();
    dialog.showModal();
    movie.play().catch(() => {});
  });
  dialog.addEventListener('close', () => {
    movie.pause();
    if (resume) hero.play().catch(() => {});
  });
  const screen = document.querySelector('.screen');
  const controls = document.querySelectorAll('[data-art]');
  controls.forEach(button => button.addEventListener('click', () => {
    controls.forEach(el => el.setAttribute('aria-pressed', el === button));
    screen.alt = button.textContent;
    screen.src = button.dataset.art;
  }));
  screen.addEventListener('error', () => {
    screen.alt = 'Functionly organization chart';
    screen.src = hero.poster;
  }, {once:true});
})();
