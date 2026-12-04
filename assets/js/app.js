/**
 * GasTrak Mati — Shared Client Helpers
 */
document.addEventListener('DOMContentLoaded', () => {
  // Confirm prompts for destructive actions using data-confirm="..."
  document.querySelectorAll('[data-confirm]').forEach((el) => {
    el.addEventListener('click', (event) => {
      const message = el.getAttribute('data-confirm') || 'Are you sure?';
      if (!window.confirm(message)) {
        event.preventDefault();
      }
    });
  });
});
