(() => {
 const frequency = document.getElementById('backup-frequency');
 if (!frequency) return;
 const update = () => document.querySelectorAll('[data-backup-period]').forEach(field => { field.hidden = field.dataset.backupPeriod !== frequency.value; });
 frequency.addEventListener('change', update);
 update();
})();
