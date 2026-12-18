(() => {
    const accountNav = document.querySelector('.site-nav nav');
    const accountMenuToggle = document.querySelector('.site-nav .burger');
    accountNav.addEventListener('click', event => {
      if (event.target.closest('a') && accountNav.classList.contains('open')) {
        accountNav.classList.remove('open');
        accountMenuToggle.setAttribute('aria-expanded', 'false');
      }
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && accountNav.classList.contains('open')) {
        accountNav.classList.remove('open');
        accountMenuToggle.setAttribute('aria-expanded', 'false');
        accountMenuToggle.focus();
      }
    });
    const passwordField=document.getElementById('password');
    const revealButton=document.querySelector('.reveal');
    revealButton.addEventListener('click',()=>{const show=passwordField.type==='password';passwordField.type=show?'text':'password';revealButton.setAttribute('aria-label',show?'Hide password':'Show password');revealButton.setAttribute('aria-pressed',String(show))});
    accountMenuToggle.addEventListener('click', () => {
      const open = accountNav.classList.toggle('open');
      accountMenuToggle.setAttribute('aria-expanded', String(open));
    });
})();
