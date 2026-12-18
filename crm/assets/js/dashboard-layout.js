/**
 * Proars CRM - Kontrol Paneli kart düzeni
 * Kart görünürlüğü ve sırası localStorage'da saklanır. Sayfa sunucudan hep
 * varsayılan sırayla gelir; bu modül yükleme anında kayıtlı düzeni uygular.
 *
 * Sözleşme (dashboard.php):
 *   [data-dash-container="kpi"]     -> sıralanabilir kap
 *   [data-dash-card="kpi-total"]    -> kap içindeki kart birimi
 */
(function () {
    'use strict';

    // Kullanıcı kimliği verisinden oluşturulan benzersiz depolama anahtarı
    // Farklı kullanıcılar farklı anahtarları kullanır; aynı oturumda farklı kullanıcılar
    // için farklı paneller sağlanır.
    var userId = document.getElementById('dashCards').getAttribute('data-user-id');
    var STORAGE_KEY = userId ? 'proars.dashboard.layout.v1.' + userId : 'proars.dashboard.layout.v1';
    var root = document.getElementById('dashCards');
    if (!root) {
        return;
    }

    var editButton = document.getElementById('dashEditToggle');
    var resetButton = document.getElementById('dashReset');
    var editing = false;
    var dragEl = null;

    function containers() {
        return Array.prototype.slice.call(root.querySelectorAll('[data-dash-container]'));
    }

    function units(container) {
        return Array.prototype.slice.call(container.querySelectorAll('[data-dash-card]'));
    }

    function idOf(el) {
        return el.getAttribute('data-dash-card');
    }

    function load() {
        try {
            var raw = localStorage.getItem(STORAGE_KEY);
            if (!raw) {
                return { order: {}, hidden: [] };
            }
            var parsed = JSON.parse(raw);
            return {
                order: parsed && typeof parsed.order === 'object' && parsed.order ? parsed.order : {},
                hidden: Array.isArray(parsed && parsed.hidden) ? parsed.hidden : []
            };
        } catch (e) {
            return { order: {}, hidden: [] };
        }
    }

    function save(state) {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
        } catch (e) {
            /* gizli mod / kota: tercih yalnızca bu oturumda geçerli olur */
        }
    }

    // Varsayılan sıra: ilk yüklemede DOM'dan okunur (sıfırlama için).
    var defaultOrder = {};
    containers().forEach(function (container) {
        defaultOrder[container.getAttribute('data-dash-container')] = units(container).map(idOf);
    });

    function applyOrder(container, order) {
        var items = units(container);
        var byId = {};
        items.forEach(function (el) { byId[idOf(el)] = el; });
        order.forEach(function (id) {
            if (byId[id]) {
                container.appendChild(byId[id]);
                delete byId[id];
            }
        });
    }

    /** Bir satırda tek kart kalırsa kalan kartı tam genişliğe açar. */
    function reflow() {
        containers().forEach(function (container) {
            if (!container.classList.contains('row')) {
                return;
            }
            // Düzenleme modunda gizli kartlar soluk olarak yer kaplar; bu
            // yüzden tam genişlik kuralı yalnızca normal görünümde uygulanır.
            var visible = units(container).filter(function (el) {
                return editing || !el.classList.contains('dash-hidden');
            });
            container.classList.toggle('dash-solo', !editing && visible.length === 1);
        });
    }

    function renderButtonState(unit) {
        var hidden = unit.classList.contains('dash-hidden');
        var hideBtn = unit.querySelector('.dash-controls [data-act="hide"]');
        if (!hideBtn) {
            return;
        }
        hideBtn.textContent = hidden ? '↺' : '×';
        hideBtn.setAttribute('aria-label', hidden ? 'Kartı geri getir' : 'Kartı kaldır');
        hideBtn.setAttribute('title', hidden ? 'Kartı geri getir' : 'Kartı kaldır');
    }

    function setHidden(unit, hidden) {
        var state = load();
        var id = idOf(unit);
        var at = state.hidden.indexOf(id);
        if (hidden && at === -1) {
            state.hidden.push(id);
        } else if (!hidden && at !== -1) {
            state.hidden.splice(at, 1);
        }
        save(state);
        unit.classList.toggle('dash-hidden', hidden);
        renderButtonState(unit);
        reflow();
    }

    function persistOrder() {
        var state = load();
        containers().forEach(function (container) {
            state.order[container.getAttribute('data-dash-container')] = units(container).map(idOf);
        });
        save(state);
    }

    function move(unit, dir) {
        var container = unit.parentElement;
        var items = units(container);
        var at = items.indexOf(unit);
        var to = at + dir;
        if (to < 0 || to >= items.length) {
            return;
        }
        if (dir < 0) {
            container.insertBefore(unit, items[to]);
        } else {
            container.insertBefore(items[to], unit);
        }
        persistOrder();
    }

    function buildControls(unit) {
        var bar = document.createElement('div');
        bar.className = 'dash-controls';
        bar.innerHTML =
            '<span class="dash-handle" aria-hidden="true" title="Sürükleyerek taşı">⠿</span>' +
            '<button type="button" class="dash-btn" data-act="up" title="Yukarı taşı" aria-label="Yukarı taşı">↑</button>' +
            '<button type="button" class="dash-btn" data-act="down" title="Aşağı taşı" aria-label="Aşağı taşı">↓</button>' +
            '<button type="button" class="dash-btn dash-btn-x" data-act="hide" title="Kartı kaldır" aria-label="Kartı kaldır">×</button>';

        bar.addEventListener('click', function (event) {
            var button = event.target.closest('[data-act]');
            if (!button) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            var act = button.getAttribute('data-act');
            if (act === 'up') {
                move(unit, -1);
            } else if (act === 'down') {
                move(unit, 1);
            } else if (act === 'hide') {
                setHidden(unit, !unit.classList.contains('dash-hidden'));
            }
        });

        unit.appendChild(bar);
    }

    function apply() {
        var state = load();
        containers().forEach(function (container) {
            var key = container.getAttribute('data-dash-container');
            applyOrder(container, state.order[key] || []);
        });
        root.querySelectorAll('[data-dash-card]').forEach(function (unit) {
            unit.classList.toggle('dash-hidden', state.hidden.indexOf(idOf(unit)) !== -1);
            renderButtonState(unit);
        });
        reflow();
    }

    function setEditing(on) {
        editing = on;
        document.body.classList.toggle('dash-editing', on);
        if (editButton) {
            editButton.setAttribute('aria-pressed', on ? 'true' : 'false');
            editButton.innerHTML = on
                ? '<i class="bi bi-check2 me-1"></i> Bitti'
                : '<i class="bi bi-sliders me-1"></i> Düzenle';
        }
        if (resetButton) {
            resetButton.classList.toggle('d-none', !on);
        }
        reflow();
    }

    // --- sürükle-bırak (yalnızca düzenleme modunda) ---
    root.addEventListener('dragstart', function (event) {
        var unit = event.target.closest('[data-dash-card]');
        if (!editing || !unit) {
            return;
        }
        dragEl = unit;
        unit.classList.add('dash-dragging');
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            try { event.dataTransfer.setData('text/plain', idOf(unit)); } catch (e) {}
        }
    });

    root.addEventListener('dragover', function (event) {
        if (!dragEl) {
            return;
        }
        var over = event.target.closest('[data-dash-card]');
        if (!over || over === dragEl || over.parentElement !== dragEl.parentElement) {
            return;
        }
        event.preventDefault();
        var box = over.getBoundingClientRect();
        var stacked = box.width > 0 && box.height > 0 && over.offsetLeft === dragEl.offsetLeft;
        var after = stacked
            ? (event.clientY - box.top) > box.height / 2
            : (event.clientX - box.left) > box.width / 2;
        over.parentElement.insertBefore(dragEl, after ? over.nextSibling : over);
    });

    root.addEventListener('dragend', function () {
        if (!dragEl) {
            return;
        }
        dragEl.classList.remove('dash-dragging');
        dragEl = null;
        persistOrder();
    });

    if (editButton) {
        editButton.addEventListener('click', function () {
            setEditing(!editing);
        });
    }

    if (resetButton) {
        resetButton.addEventListener('click', function () {
            try { localStorage.removeItem(STORAGE_KEY); } catch (e) {}
            containers().forEach(function (container) {
                var key = container.getAttribute('data-dash-container');
                applyOrder(container, defaultOrder[key] || []);
            });
            root.querySelectorAll('[data-dash-card]').forEach(function (unit) {
                unit.classList.remove('dash-hidden');
                renderButtonState(unit);
            });
            reflow();
        });
    }

    // Kart birimlerine kontrol çubuğunu ekle, ardından kayıtlı düzeni uygula.
    root.querySelectorAll('[data-dash-card]').forEach(buildControls);
    apply();
})();
