import './styles/app.css';

function initWorkspace(): void {
  const root = document.documentElement;
  root.dataset.appReady = 'true';
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initWorkspace, { once: true });
} else {
  initWorkspace();
}
