(() => {
  'use strict';

  const announce = (message) => {
    let status = document.getElementById('app-connectivity-status');
    if (!status) {
      status = document.createElement('div');
      status.id = 'app-connectivity-status';
      status.className = 'app-connectivity-status';
      status.setAttribute('role', 'status');
      status.setAttribute('aria-live', 'polite');
      document.body.prepend(status);
    }
    status.textContent = message;
    status.hidden = false;
  };

  const updateConnection = () => {
    if (!navigator.onLine) {
      announce('You are offline. Previously opened private pages are not stored on this device. Reconnect to continue.');
      return;
    }
    const status = document.getElementById('app-connectivity-status');
    if (status) {
      status.textContent = 'Connection restored.';
      window.setTimeout(() => { status.hidden = true; }, 3500);
    }
  };

  window.addEventListener('offline', updateConnection);
  window.addEventListener('online', updateConnection);
  if (!navigator.onLine) updateConnection();

  if ('serviceWorker' in navigator && window.isSecureContext) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('./sw.js', { scope: './' }).catch(() => {
        // The application remains fully usable when offline support is unavailable.
      });
    });
  }

  let installPrompt = null;
  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    installPrompt = event;
    if (document.getElementById('app-install-button')) return;

    const button = document.createElement('button');
    button.type = 'button';
    button.id = 'app-install-button';
    button.className = 'app-install-button';
    button.textContent = 'Install app';
    button.setAttribute('aria-label', 'Install Education ERP on this device');
    button.addEventListener('click', async () => {
      if (!installPrompt) return;
      installPrompt.prompt();
      await installPrompt.userChoice;
      installPrompt = null;
      button.remove();
    });
    document.body.append(button);
  });

  window.addEventListener('appinstalled', () => {
    installPrompt = null;
    document.getElementById('app-install-button')?.remove();
    announce('Education ERP has been installed on this device.');
  });
})();
