/* Progressive enhancement; server validation and authorization are authoritative. */
document.addEventListener('DOMContentLoaded', function () {
    var root = document.querySelector('.mr-admin');
    if (!root) { return; }
    root.querySelectorAll('[data-byte-limit]').forEach(function (field) {
        var help = document.getElementById(field.getAttribute('aria-describedby'));
        var count = help && help.querySelector('.mr-byte-count');
        function update() {
            var value = field.tagName === 'TEXTAREA' ? field.value.replace(/\r\n|\r|\n/g, ' ') : field.value;
            var bytes = new TextEncoder().encode(value).length;
            var limit = Number(field.dataset.byteLimit);
            if (count) {
                count.textContent = bytes + ' / ' + limit + ' bytes';
                count.classList.toggle('is-over', bytes > limit);
            }
            field.setCustomValidity(bytes > limit ? help.textContent : '');
        }
        field.addEventListener('input', update);
        update();
    });
    root.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.dataset.confirm)) { event.preventDefault(); return; }
            var confirmed = document.createElement('input');
            confirmed.type = 'hidden'; confirmed.name = 'confirm_revoke'; confirmed.value = '1';
            form.appendChild(confirmed);
        });
    });
});
