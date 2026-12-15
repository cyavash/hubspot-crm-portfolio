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
  const reduced = matchMedia('(prefers-reduced-motion: reduce)');
  const desktop = matchMedia('(min-width:1141px) and (hover:hover)');
  const header = document.querySelector('.mast');
  let timer;
  nav.querySelectorAll('summary').forEach(summary => {
    summary.addEventListener('pointerenter', e => {
      if (!desktop.matches || e.pointerType !== 'mouse') return;
      clearTimeout(timer);
      timer = setTimeout(() => {
        close();
        summary.parentElement.open = true;
      }, 120);
    });
    summary.addEventListener('pointerleave', () => clearTimeout(timer));
  });
  header.addEventListener('pointerleave', () => {
    if (desktop.matches) timer = setTimeout(close, 170);
  });
  header.addEventListener('pointerenter', () => clearTimeout(timer));
  header.addEventListener('focusout', e => {
    if (e.relatedTarget && !header.contains(e.relatedTarget)) close();
  });
  const controls = [...document.querySelectorAll('[data-art]')];
  let selected = 0, request = 0, cycling = true;
  const switchTo = async index => {
    const token = ++request;
    const button = controls[index];
    const next = new Image();
    next.src = button.dataset.art;
    try { await next.decode(); } catch { return; }
    if (token !== request) return;
    selected = index;
    controls.forEach(el => el.setAttribute('aria-pressed', el === button));
    screen.alt = button.textContent;
    screen.src = next.src;
    if (!reduced.matches) screen.animate([{opacity:.35,transform:'translateY(6px)'},{opacity:1,transform:'none'}],{duration:380,easing:'ease-out'});
  };
  controls.forEach((button,index) => button.addEventListener('click', () => {
    cycling = false;
    switchTo(index);
  }));
  const explorer = screen.closest('section');
  const pause = document.createElement('button');
  pause.className = 'rotation';
  pause.textContent = 'Pause tour';
  explorer.append(pause);
  const sync = () => {
    pause.hidden = reduced.matches;
    pause.textContent = cycling ? 'Pause tour' : 'Play tour';
  };
  pause.onclick = () => { cycling = !cycling; sync(); };
  reduced.addEventListener('change', sync);
  explorer.querySelector('.switches').addEventListener('click',sync);
  sync();
  setInterval(() => {
    const rect = screen.getBoundingClientRect();
    if (cycling && !reduced.matches && !document.hidden && !dialog.open &&
        rect.top < innerHeight * .7 && rect.bottom > innerHeight * .3 &&
        !explorer.querySelector('.switches:hover'))
      switchTo((selected+1)%controls.length);
  }, 5300);
  const track = document.querySelector('.track');
  const slides = [...track.children];
  const dots = [...document.querySelectorAll('.dots button')];
  const [prev,next] = document.querySelectorAll('.arrows button');
  let current = 0;
  const show = index => {
    current = Math.max(0,Math.min(index,slides.length-1));
    track.style.transform = 'translateX(calc(-' + current*100 + '% - ' + current*48 + 'px))';
    slides.forEach((el,i) => {
      el.inert = current !== i;
      dots[i].setAttribute('aria-pressed', current === i);
    });
    prev.disabled = current === 0;
    next.disabled = current === slides.length-1;
  };
  prev.onclick = () => show(current-1);
  next.onclick = () => show(current+1);
  dots.forEach((el,i) => el.onclick = () => show(i));
  let start;
  track.addEventListener('touchstart', e => start = e.touches[0], {passive:true});
  track.addEventListener('touchend', e => {
    if (!start) return;
    const dx = start.clientX - e.changedTouches[0].clientX;
    if (Math.abs(dx)>50 && Math.abs(dx)>Math.abs(start.clientY-e.changedTouches[0].clientY))
      show(current+Math.sign(dx));
    start = null;
  });
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries => {
      entries.forEach(entry => {
        if (!entry.isIntersecting) return;
        observer.unobserve(entry.target);
        if (!reduced.matches) entry.target.classList.add('arrive');
      });
    }, {rootMargin:'0px 0px 45px'});
    document.querySelectorAll('.trust h2,.trust img,.dsc-head,.wrap h2,.grid a,aside,.cards a,.closing').forEach((el,i) => {
      el.style.setProperty('--delay', (i%4)*45+'ms');
      observer.observe(el);
    });
  }
})();
