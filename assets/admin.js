(function () {
    var root = document.querySelector(".sun-opt");
    if (!root || !window.sunOptAdmin) {
        return;
    }

    var tabs = root.querySelectorAll("[data-sun-tab]");
    var panels = root.querySelectorAll("[data-sun-panel]");
    var toast = document.getElementById("sun-opt-toast");
    var live = document.getElementById("sun-opt-live");
    var busy = false;
    var psiWaitTimer = 0;
    var psiWaitLeft = 24;

    function schedulePsiWait(state) {
        window.clearTimeout(psiWaitTimer);
        if (!state || !state.has_scan || (state.pagespeed_ready && state.browser_ready) || psiWaitLeft <= 0) {
            return;
        }
        psiWaitTimer = window.setTimeout(function () {
            psiWaitLeft -= 1;
            request("state").then(function (payload) {
                if (payload && payload.success) {
                    applyState(payload.data.state);
                } else {
                    schedulePsiWait(state);
                }
            }).catch(function () {
                schedulePsiWait(state);
            });
        }, 5000);
    }

    function openTab(name) {
        tabs.forEach(function (tab) {
            tab.classList.toggle("is-active", tab.getAttribute("data-sun-tab") === name);
        });
        panels.forEach(function (panel) {
            panel.classList.toggle("is-active", panel.getAttribute("data-sun-panel") === name);
        });
    }

    tabs.forEach(function (tab) {
        tab.addEventListener("click", function () {
            openTab(tab.getAttribute("data-sun-tab"));
        });
    });

    openTab(root.getAttribute("data-sun-open") || "score");

    function showToast(message, kind) {
        if (!toast) {
            return;
        }
        toast.hidden = false;
        toast.className = "sun-opt__toast is-" + (kind || "ok");
        toast.textContent = message;
        window.clearTimeout(showToast.timer);
        showToast.timer = window.setTimeout(function () {
            toast.hidden = true;
        }, 4200);
    }

    function setLive(text) {
        if (live) {
            live.textContent = text;
        }
    }

    function badge(text, tone) {
        var span = document.createElement("span");
        span.className = "sun-opt__badge";
        if (tone === "do" || tone === "finished" || tone === "ok") {
            span.className += " is-do is-ok";
        } else if (["later", "manual", "queued", "launched", "running", "wait"].indexOf(tone) !== -1) {
            span.className += " is-later is-wait";
        } else if (["skip", "error", "bad"].indexOf(tone) !== -1) {
            span.className += " is-skip is-bad";
        }
        span.textContent = text;
        return span;
    }

    function clear(node) {
        while (node && node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function renderChain(state) {
        var chain = document.getElementById("sun-opt-chain");
        if (!chain) {
            return;
        }
        var items = chain.querySelectorAll("li");
        if (items[0]) {
            items[0].className = state.has_scan ? "is-done" : "is-now";
        }
        if (items[1]) {
            items[1].className = state.has_plan ? "is-done" : (state.has_scan ? "is-now" : "");
        }
    }

    function renderScan(state) {
        var box = document.getElementById("sun-opt-scan");
        var riskBtn = document.getElementById("sun-opt-risk-btn");
        if (riskBtn) {
            riskBtn.disabled = !state.has_scan;
        }
        if (!box) {
            return;
        }
        clear(box);
        if (!state.has_scan) {
            var empty = document.createElement("p");
            empty.className = "sun-opt__empty";
            empty.textContent = "Сначала нажмите «Проверить сайт». Пока нет проверки, риски снимать рано.";
            box.appendChild(empty);
            return;
        }
        var verdict = document.createElement("p");
        verdict.className = "sun-opt__verdict " + (state.worth ? "is-worth" : "is-calm");
        verdict.textContent = state.verdict || "";
        box.appendChild(verdict);
        if (state.scan_note) {
            var note = document.createElement("p");
            note.className = "sun-opt__hint";
            note.textContent = state.scan_note;
            box.appendChild(note);
        }
        var facts = state.facts || {};
        var http = state.http || {};
        var grid = document.createElement("div");
        grid.className = "sun-opt__grid sun-opt__grid--facts";
        [
            ["Протокол", http.protocol || "нет данных"],
            ["Ответ сервера", http.ttfb_ms ? (http.ttfb_ms + " мс") : "нет данных"],
            ["HTML", facts.html || "нет данных"],
            ["CSS / JS", (facts.css || "0") + " / " + (facts.js || "0")],
            ["WebP", facts.webp || "нет данных"],
            ["HTML-кэш", facts.cache || "нет данных"],
            ["Плагины", facts.plugins || "нет данных"]
        ].forEach(function (pair) {
            var card = document.createElement("div");
            card.className = "sun-opt__stat";
            var label = document.createElement("span");
            label.textContent = pair[0];
            var value = document.createElement("strong");
            value.textContent = pair[1];
            card.appendChild(label);
            card.appendChild(value);
            grid.appendChild(card);
        });
        box.appendChild(grid);
        if (state.findings && state.findings.length) {
            var list = document.createElement("ul");
            list.className = "sun-opt__findings";
            state.findings.forEach(function (row) {
                var item = document.createElement("li");
                var title = document.createElement("strong");
                title.textContent = row.title || "";
                var detail = document.createElement("span");
                detail.textContent = row.detail || "";
                item.appendChild(title);
                item.appendChild(detail);
                list.appendChild(item);
            });
            box.appendChild(list);
        } else {
            var none = document.createElement("p");
            none.className = "sun-opt__empty";
            none.textContent = "Заметных проблем по этой проверке нет.";
            box.appendChild(none);
        }
        if (state.scan_urls && state.scan_urls.length) {
            var checked = document.createElement("p");
            checked.className = "sun-opt__hint";
            checked.textContent = "Проверены страницы: " + state.scan_urls.join(", ");
            box.appendChild(checked);
        }
        renderPlugins(box, state);
        renderBrowser(box, state);
        renderPageSpeed(box, state);
        schedulePsiWait(state);
    }

    function renderPlugins(box, state) {
        var wrap = document.createElement("div");
        wrap.className = "sun-opt__psi";
        var title = document.createElement("h3");
        title.textContent = "Плагины";
        wrap.appendChild(title);
        var plugins = state.plugins || {};
        if (!plugins.active_count && plugins.active_count !== 0) {
            var empty = document.createElement("p");
            empty.className = "sun-opt__empty";
            empty.textContent = "Разбор плагинов появится после проверки сайта.";
            wrap.appendChild(empty);
            box.appendChild(wrap);
            return;
        }
        var hint = document.createElement("p");
        hint.className = "sun-opt__hint";
        hint.textContent = "Активных плагинов: " + plugins.active_count + ". На этом шаге они не выключаются.";
        wrap.appendChild(hint);
        var rows = [];
        (plugins.overlap || []).forEach(function (row) {
            rows.push(["Несколько хозяев: " + (row.task || ""), (row.plugins || []).join(", ")]);
        });
        (plugins.loads_everywhere || []).forEach(function (row) {
            rows.push([
                row.name || row.slug || "",
                row.keep ? "Нужен сайту, но грузит файлы на всех проверенных страницах." : "Грузит CSS или JS на всех проверенных страницах."
            ]);
        });
        (plugins.review || []).forEach(function (row) {
            rows.push([row.name || "", row.reason || "Кандидат на проверку нужности."]);
        });
        if (!rows.length) {
            var none = document.createElement("p");
            none.className = "sun-opt__empty";
            none.textContent = "По плагинам явных пересечений на этой выборке нет.";
            wrap.appendChild(none);
        } else {
            var list = document.createElement("ul");
            list.className = "sun-opt__findings";
            rows.forEach(function (pair) {
                var item = document.createElement("li");
                var name = document.createElement("strong");
                name.textContent = pair[0];
                var detail = document.createElement("span");
                detail.textContent = pair[1];
                item.appendChild(name);
                item.appendChild(detail);
                list.appendChild(item);
            });
            wrap.appendChild(list);
        }
        box.appendChild(wrap);
    }

    function renderBrowser(box, state) {
        var wrap = document.createElement("div");
        wrap.className = "sun-opt__psi";
        var title = document.createElement("h3");
        title.textContent = "Консоль и сеть";
        wrap.appendChild(title);
        var browser = state.browser || {};
        if (!state.browser_ready) {
            var wait = document.createElement("p");
            wait.className = "sun-opt__empty";
            wait.textContent = "Консоль и сеть ещё не сняты. Их снимает агент в Cursor: главная и несколько шаблонов, как гость.";
            wrap.appendChild(wait);
            box.appendChild(wrap);
            return;
        }
        if (browser.error) {
            var err = document.createElement("p");
            err.className = "sun-opt__empty";
            err.textContent = "Консоль снять не удалось: " + browser.error;
            wrap.appendChild(err);
            box.appendChild(wrap);
            return;
        }
        (browser.pages || []).forEach(function (page) {
            var url = document.createElement("p");
            url.className = "sun-opt__hint";
            url.textContent = page.url || "";
            wrap.appendChild(url);
            var items = [];
            (page.console || []).forEach(function (row) {
                items.push([row.noise ? "Шум консоли" : "Ошибка JavaScript", row.text || ""]);
            });
            (page.failed || []).forEach(function (row) {
                items.push(["Запрос " + (row.status || 0), row.url || ""]);
            });
            (page.mixed || []).forEach(function (mixed) {
                items.push(["Mixed content", mixed]);
            });
            if (!items.length) {
                var clean = document.createElement("p");
                clean.className = "sun-opt__empty";
                clean.textContent = "На этой странице ошибок консоли и битых запросов не видно.";
                wrap.appendChild(clean);
                return;
            }
            var list = document.createElement("ul");
            list.className = "sun-opt__findings";
            items.forEach(function (pair) {
                var item = document.createElement("li");
                var name = document.createElement("strong");
                name.textContent = pair[0];
                var detail = document.createElement("span");
                detail.textContent = pair[1];
                item.appendChild(name);
                item.appendChild(detail);
                list.appendChild(item);
            });
            wrap.appendChild(list);
        });
        box.appendChild(wrap);
    }

    function psiLabel(ms) {
        if (ms === null || ms === undefined || ms === "") {
            return "нет данных";
        }
        if (ms >= 1000) {
            return String(Math.round(ms / 100) / 10).replace(".", ",") + " с";
        }
        return String(ms) + " мс";
    }

    function renderPageSpeed(box, state) {
        var wrap = document.createElement("div");
        wrap.className = "sun-opt__psi";
        var title = document.createElement("h3");
        title.textContent = "PageSpeed";
        wrap.appendChild(title);
        var psi = state.pagespeed || {};
        if (!state.pagespeed_ready) {
            var wait = document.createElement("p");
            wait.className = "sun-opt__empty";
            wait.textContent = "Цифры PageSpeed ещё не сняты. Их снимает агент в Cursor: главная, телефон и компьютер. Плагин Google сам не вызывает.";
            wrap.appendChild(wait);
            box.appendChild(wrap);
            return;
        }
        if (psi.error) {
            var err = document.createElement("p");
            err.className = "sun-opt__empty";
            err.textContent = "PageSpeed снять не удалось: " + psi.error;
            wrap.appendChild(err);
            box.appendChild(wrap);
            return;
        }
        var mobile = psi.mobile || {};
        var desktop = psi.desktop || {};
        var tableWrap = document.createElement("div");
        tableWrap.className = "sun-opt__table";
        var table = document.createElement("table");
        table.className = "widefat striped";
        table.innerHTML = "<thead><tr><th></th><th>Телефон</th><th>Компьютер</th></tr></thead>";
        var body = document.createElement("tbody");
        [
            ["Оценка", mobile.score, desktop.score, false],
            ["LCP", mobile.lcp_ms, desktop.lcp_ms, true],
            ["CLS", mobile.cls, desktop.cls, false],
            ["TBT", mobile.tbt_ms, desktop.tbt_ms, true],
            ["Вес", mobile.weight_bytes, desktop.weight_bytes, false]
        ].forEach(function (row) {
            var tr = document.createElement("tr");
            var name = document.createElement("td");
            name.textContent = row[0];
            tr.appendChild(name);
            [row[1], row[2]].forEach(function (value) {
                var td = document.createElement("td");
                if (value === null || value === undefined || value === "") {
                    td.textContent = "нет данных";
                } else if (row[3]) {
                    td.textContent = psiLabel(value);
                } else if (row[0] === "Вес") {
                    td.textContent = Math.round(value / 1024) + " КБ";
                } else {
                    td.textContent = String(value);
                }
                tr.appendChild(td);
            });
            body.appendChild(tr);
        });
        table.appendChild(body);
        tableWrap.appendChild(table);
        wrap.appendChild(tableWrap);
        if (psi.field && (psi.field.lcp_ms || psi.field.cls !== undefined || psi.field.overall)) {
            var field = document.createElement("p");
            field.className = "sun-opt__hint";
            field.textContent = "Полевые данные Chrome: LCP " + psiLabel(psi.field.lcp_ms) + ", CLS " + (psi.field.cls === null || psi.field.cls === undefined ? "нет данных" : psi.field.cls) + (psi.field.overall ? ", итог " + psi.field.overall : "") + ".";
            wrap.appendChild(field);
        }
        box.appendChild(wrap);
    }

    function renderRisks(state) {
        var box = document.getElementById("sun-opt-risks");
        var profile = document.getElementById("sun-opt-profile");
        var scheme = document.getElementById("sun-opt-scheme");
        var write = document.getElementById("sun-opt-write");
        if (profile) {
            profile.textContent = state.profile || "ещё не снят";
        }
        if (scheme) {
            scheme.textContent = state.scheme || "ещё не выбрана";
        }
        if (write) {
            write.textContent = state.has_plan
                ? (state.write_allowed ? "разрешена бэкапом" : "заблокирована")
                : (state.has_scan ? "сначала снимите риски" : "сначала проверьте сайт");
        }
        if (!box) {
            return;
        }
        clear(box);
        if (!state.has_plan) {
            var empty = document.createElement("p");
            empty.className = "sun-opt__empty";
            empty.textContent = state.has_scan
                ? "Таблица появится после снятия рисков."
                : "Сначала проверка сайта, потом риски.";
            box.appendChild(empty);
            return;
        }
        var wrap = document.createElement("div");
        wrap.className = "sun-opt__table";
        var table = document.createElement("table");
        table.className = "widefat striped sun-opt__risks";
        table.innerHTML = "<thead><tr><th>Шаг</th><th>Решение</th><th>Риск</th><th>Почему</th></tr></thead>";
        var body = document.createElement("tbody");
        (state.risks || []).forEach(function (row) {
            var tr = document.createElement("tr");
            ["step", "decision_label", "risk", "reason"].forEach(function (key, index) {
                var td = document.createElement("td");
                if (index === 1) {
                    td.appendChild(badge(row.decision_label || row.decision || "", row.decision || ""));
                } else {
                    td.textContent = row[key] || "";
                }
                tr.appendChild(td);
            });
            body.appendChild(tr);
        });
        table.appendChild(body);
        wrap.appendChild(table);
        box.appendChild(wrap);
        if (state.checked && state.checked.length) {
            var checked = document.createElement("p");
            checked.className = "sun-opt__hint";
            checked.textContent = "Проверены страницы: " + state.checked.join(", ");
            box.appendChild(checked);
        }
    }

    function renderOwners(state) {
        var box = document.getElementById("sun-opt-owners");
        if (!box) {
            return;
        }
        clear(box);
        (state.owners || []).forEach(function (row) {
            var card = document.createElement("div");
            card.className = "sun-opt__owner";
            var label = document.createElement("span");
            label.textContent = row.label || "";
            var value = document.createElement("strong");
            value.textContent = row.value || "нет";
            card.appendChild(label);
            card.appendChild(value);
            box.appendChild(card);
        });
    }

    function renderJournal(state) {
        var box = document.getElementById("sun-opt-journal");
        if (!box) {
            return;
        }
        clear(box);
        if (!state.journal || !state.journal.length) {
            var empty = document.createElement("p");
            empty.className = "sun-opt__empty";
            empty.textContent = "Записей ещё нет.";
            box.appendChild(empty);
            return;
        }
        var wrap = document.createElement("div");
        wrap.className = "sun-opt__table";
        var table = document.createElement("table");
        table.className = "widefat striped";
        table.innerHTML = "<thead><tr><th>Время</th><th>Команда</th><th>Сухой прогон</th><th>Результат</th></tr></thead>";
        var body = document.createElement("tbody");
        state.journal.forEach(function (row) {
            var tr = document.createElement("tr");
            var time = document.createElement("td");
            time.textContent = row.time || "";
            var ability = document.createElement("td");
            var code = document.createElement("code");
            code.textContent = row.ability || "";
            ability.appendChild(code);
            var dry = document.createElement("td");
            dry.appendChild(badge(row.dry_run ? "да" : "нет", row.dry_run ? "wait" : ""));
            var ok = document.createElement("td");
            ok.appendChild(badge(row.ok ? "ок" : "ошибка", row.ok ? "ok" : "bad"));
            tr.appendChild(time);
            tr.appendChild(ability);
            tr.appendChild(dry);
            tr.appendChild(ok);
            body.appendChild(tr);
        });
        table.appendChild(body);
        wrap.appendChild(table);
        box.appendChild(wrap);
    }

    function applyState(state) {
        if (!state) {
            return;
        }
        renderChain(state);
        renderScan(state);
        renderRisks(state);
        renderOwners(state);
        renderJournal(state);
        setLive("Готово");
    }

    function request(action, extra) {
        var body = new FormData();
        body.append("action", "sun_opt");
        body.append("nonce", window.sunOptAdmin.nonce);
        body.append("do", action);
        Object.keys(extra || {}).forEach(function (key) {
            body.append(key, extra[key]);
        });
        return fetch(window.sunOptAdmin.ajaxUrl, {
            method: "POST",
            credentials: "same-origin",
            body: body
        }).then(function (response) {
            return response.json();
        });
    }

    function bindForms(scope) {
        (scope || root).querySelectorAll("form[data-sun-action]").forEach(function (form) {
            if (form.getAttribute("data-sun-bound") === "1") {
                return;
            }
            form.setAttribute("data-sun-bound", "1");
            form.addEventListener("submit", function (event) {
                event.preventDefault();
                if (busy) {
                    return;
                }
                var action = form.getAttribute("data-sun-action");
                var extra = {};
                var urls = form.querySelector("[name=urls]");
                if (urls) {
                    extra.urls = urls.value;
                }
                busy = true;
                root.classList.add("is-busy");
                if (action === "scan") {
                    psiWaitLeft = 24;
                }
                setLive(action === "scan" ? "Проверяю сайт…" : (action === "preflight" ? "Снимаю риски…" : "Сохраняю…"));
                request(action, extra).then(function (payload) {
                    busy = false;
                    root.classList.remove("is-busy");
                    if (!payload || !payload.success) {
                        var error = payload && payload.data && payload.data.message ? payload.data.message : "Запрос не прошёл.";
                        showToast(error, "bad");
                        if (payload && payload.data && payload.data.state) {
                            applyState(payload.data.state);
                        } else {
                            setLive("Ошибка");
                        }
                        return;
                    }
                    showToast(payload.data.message || "Готово.", "ok");
                    applyState(payload.data.state);
                    openTab("score");
                }).catch(function () {
                    busy = false;
                    root.classList.remove("is-busy");
                    setLive("Ошибка");
                    showToast("Сеть не ответила.", "bad");
                });
            });
        });
    }

    bindForms(root);
    request("state").then(function (payload) {
        if (payload && payload.success) {
            applyState(payload.data.state);
        }
    }).catch(function () {});
}());
