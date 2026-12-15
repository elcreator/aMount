@verbatim
    // ------------------------------------------------------------------
    // Google Drive, OneDrive, Dropbox: connecting without keys
    // ------------------------------------------------------------------

    /** Drivers with a "Connect" button, and the field of theirs that offers it. */
    var CONNECT_FIELD = { gdrive: 'auth', onedrive: 'connection', dropbox: 'connection' };

    /** What a new form starts with: the simplest way this site is set up for. */
    function connectDefault(driverId, fieldName, value) {
        if (driverId === 'gdrive' && fieldName === 'auth' && !S.cloud.robot && (S.cloud.connect || []).indexOf('gdrive') >= 0) { return 'connect'; }
        return value;
    }

    /**
     * The part of the form that says what to do: the address to share a folder with, or the button.
     * `values()` reads the form; paint() follows it.
     */
    function connectGuide(driver, existing, values) {
        var el = h('div', { 'class': 'am-guide', 'aria-live': 'polite' });

        function setUp(text) {
            add(el, h('div', { 'class': 'am-alert am-alert-warn' }, [
                h('span', { text: text + ' ' }),
                S.flags.is_admin ? btn(t('ui_apps_open'), { small: true, icon: 'cog', onclick: function () { appsDialog(paint); } }) : null
            ]));
        }

        function paintRobot() {
            var own = existing && existing.config ? existing.config.robot : '';
            var address = own || S.cloud.robot;
            if (!address) { setUp(t('ui_robot_none')); return; }
            add(el, [
                h('span', { 'class': 'am-label', text: t('ui_robot_address') }),
                commandLine(address),
                h('p', { 'class': 'am-help', text: t('ui_robot_steps') }),
                S.cloud.robot_shared ? h('p', { 'class': 'am-help', text: t('ui_robot_shared') }) : null
            ]);
        }

        function paintConnect(v) {
            if ((S.cloud.connect || []).indexOf(driver.id) < 0) { setUp(t('ui_connect_none')); return; }
            // A permission for the app's folder does not open the whole drive: it has to be asked for anew.
            var same = !existing || !existing.config || (v.access || '') === (existing.config.granted_access || '');
            var granted = (S.cloud.granted || {})[driver.id];
            var done = existing ? existing.connected === true && same : granted !== undefined && granted === (v.access || '');
            var query = ['driver=' + encodeURIComponent(driver.id)];
            if (v.access) { query.push('access=' + encodeURIComponent(v.access)); }
            if (existing) { query.push('mount=' + encodeURIComponent(existing.uuid)); }
            var link = h('a', { 'class': 'am-btn am-btn-small am-connect' + (done ? '' : ' am-btn-primary'), target: '_top' }, [
                icon('plug'), h('span', { text: t(done ? 'ui_connect_again' : 'ui_connect_button') })
            ]);
            link.setAttribute('href', [BASE + '/connect/start', query.join('&')].join('?'));
            add(el, [
                h('p', { 'class': 'am-help', text: t('ui_connect_help_' + driver.id) }),
                h('p', { 'class': 'am-msg' + (done ? ' is-ok' : ''), text: t(!done ? 'ui_connect_needed' : (existing ? 'ui_connect_connected' : 'ui_connect_ready')) }),
                link,
                h('p', { 'class': 'am-help', text: t('ui_connect_unsaved') })
            ]);
        }

        function paint() {
            clear(el);
            var v = values();
            var way = v[CONNECT_FIELD[driver.id]];
            if (v.access === 'full' || way === 'oauth') {
                add(el, h('div', { 'class': 'am-alert am-alert-warn', text: t(way === 'oauth' ? 'ui_whole_drive_token' : 'ui_whole_drive') }));
            }
            if (way === 'robot') { paintRobot(); }
            if (way === 'connect') { paintConnect(v); }
            el.hidden = !el.firstChild;
        }

        return { el: el, paint: paint };
    }

    /** An administrator's one-time set-up: service accounts to share folders with, and the "Connect" apps. */
    function appsDialog(onChange) {
        var box = openModal({ title: t('ui_apps_title'), sticky: true, onClose: function () { if (onChange) { onChange(); } } });
        add(box.foot, btn(t('ui_close'), { onclick: function () { box.close(); } }));
        box.body.classList.add('am-apps');
        add(box.body, h('p', { 'class': 'am-help', text: t('ui_loading') }));

        function failed(r, msg, fields) {
            var left = applyErrors(fields || {}, r && r.errors);
            setMsg(msg, left.length ? left.join(' ') : (r && r.errors ? '' : errMsg(r)), 'error');
        }

        function changed(r) {
            announce(t('ui_apps_saved'));
            draw(r);
            loadBoot(true);
        }

        /** "Who may use it": the choice, and the manager when it is one. */
        function accessPicker(users, robot, onPick) {
            var access = h('select');
            ['admins', 'user', 'all'].forEach(function (a) { add(access, h('option', { value: a, text: t('ui_apps_access_' + a) })); });
            access.value = robot ? robot.access : 'admins';
            var user = h('select', { 'aria-label': t('ui_apps_robot_user') });
            add(user, h('option', { value: '', text: t('ui_apps_robot_user') }));
            users.forEach(function (u) { add(user, h('option', { value: String(u.id), text: u.name })); });
            user.value = robot && robot.user_id ? String(robot.user_id) : '';
            var note = h('p', { 'class': 'am-help', text: t('ui_apps_access_all_note') });
            var accessF = field(t('ui_apps_robot_access'), access);
            var el = h('div', null, [accessF.el, user, note]);
            function show() { user.hidden = access.value !== 'user'; note.hidden = access.value !== 'all'; }
            function pick() { show(); if (onPick && (access.value !== 'user' || user.value)) { onPick(value()); } }
            function value() { return { access: access.value, user_id: access.value === 'user' ? user.value : '' }; }
            access.addEventListener('change', pick);
            user.addEventListener('change', pick);
            show();
            return { el: el, value: value, disable: function () { access.disabled = user.disabled = true; } };
        }

        function robotCard(r, data) {
            var msg = h('p', { 'class': 'am-msg', role: 'status' });
            var picker = accessPicker(data.users, r, function (v) {
                api('POST', '/connect/robots/' + encodeURIComponent(r.id), v).then(function (res) {
                    if (!res || res.ok === false) { failed(res, msg); return; }
                    changed(res);
                });
            });
            var fixed = r.source === 'config';
            if (fixed) { picker.disable(); }
            return h('article', { 'class': 'am-card' }, [
                commandLine(r.email), picker.el, msg,
                fixed ? h('p', { 'class': 'am-help', text: t('ui_apps_from_config') }) : h('div', { 'class': 'am-card-actions' }, btn(t('ui_apps_robot_remove'), { small: true, danger: true, icon: 'trash', onclick: function () {
                    confirmBox({ title: t('ui_apps_robot_remove'), message: t('ui_apps_robot_remove_confirm', { email: r.email }), confirm: t('ui_apps_robot_remove'), danger: true }).then(function (c) {
                        if (!c.ok) { return; }
                        api('POST', '/connect/robots/' + encodeURIComponent(r.id) + '/delete', {}).then(function (res) {
                            if (!res || res.ok === false) { failed(res, msg); return; }
                            changed(res);
                        });
                    });
                } }))
            ]);
        }

        function robotForm(data) {
            var json = field(t('ui_apps_robot_json'), h('textarea', { rows: '4', spellcheck: 'false', autocomplete: 'off' }), { required: true });
            var picker = accessPicker(data.users, null, null);
            var msg = h('p', { 'class': 'am-msg', role: 'status' });
            return h('div', { 'class': 'am-card' }, [json.el, picker.el, msg, h('div', { 'class': 'am-card-actions' }, btn(t('ui_apps_robot_add'), { small: true, icon: 'plus', onclick: function (b) {
                b.disabled = true;
                var v = picker.value();
                api('POST', '/connect/robots', { json: json.input.value, access: v.access, user_id: v.user_id }).then(function (r) {
                    b.disabled = false;
                    if (!r || r.ok === false) { failed(r, msg, { json: json }); return; }
                    changed(r);
                });
            } }))]);
        }

        function appCard(id, c) {
            var driver = driverById(id);
            var fixed = c.source === 'config';
            var names = id === 'dropbox' ? ['f_app_key', 'f_app_secret'] : ['f_client_id', 'f_client_secret'];
            var fields = {
                client_id: field(t(names[0]), h('input', { type: 'text', autocomplete: 'off', spellcheck: 'false' })),
                client_secret: field(t(names[1]), h('input', { type: 'password', autocomplete: 'new-password', placeholder: c.set ? t('ui_secret_saved_placeholder') : '' }))
            };
            if (id === 'onedrive') {
                fields.tenant = field(t('f_tenant'), h('input', { type: 'text', autocomplete: 'off', spellcheck: 'false' }), { help: t('h_onedrive_tenant') });
                fields.tenant.input.value = c.tenant || 'common';
            }
            fields.client_id.input.value = c.client_id || '';
            var msg = h('p', { 'class': 'am-msg', role: 'status' });

            function save(body) {
                api('POST', '/connect/apps/' + encodeURIComponent(id), body).then(function (r) {
                    if (!r || r.ok === false) { failed(r, msg, fields); return; }
                    changed(r);
                });
            }

            Object.keys(fields).forEach(function (k) { fields[k].input.disabled = fixed; });
            return h('section', { 'class': 'am-card' }, [
                h('h4', { 'class': 'am-card-title', text: driver ? driver.label : id }),
                h('p', { 'class': 'am-help', text: t('ui_apps_' + id + '_help') }),
                Object.keys(fields).map(function (k) { return fields[k].el; }),
                msg,
                fixed ? h('p', { 'class': 'am-help', text: t('ui_apps_from_config') }) : h('div', { 'class': 'am-card-actions' }, [
                    btn(t('ui_save'), { small: true, icon: 'check', onclick: function () {
                        var body = {};
                        Object.keys(fields).forEach(function (k) { body[k] = fields[k].input.value.trim(); });
                        save(body);
                    } }),
                    c.set ? btn(t('ui_apps_forget'), { small: true, danger: true, onclick: function () { save({ client_id: '' }); } }) : null
                ])
            ]);
        }

        function draw(r) {
            clear(box.body);
            var insecure = /^http:\/\/(?!localhost[:/]|127\.0\.0\.1[:/])/.test(r.redirect_uri);
            add(box.body, [
                h('p', { 'class': 'am-help', text: t('ui_apps_intro') }),
                h('h3', { text: t('ui_apps_robots') }),
                h('p', { 'class': 'am-help', text: t('ui_apps_robots_help') }),
                (r.robots || []).map(function (one) { return robotCard(one, r); }),
                robotForm(r),
                h('h3', { text: t('ui_apps_connect') }),
                h('span', { 'class': 'am-label', text: t('ui_apps_redirect') }),
                commandLine(r.redirect_uri),
                insecure ? h('div', { 'class': 'am-alert am-alert-warn', text: t('ui_apps_redirect_http') }) : null,
                Object.keys(r.clients || {}).map(function (id) { return appCard(id, r.clients[id]); })
            ]);
        }

        api('GET', '/connect/apps').then(function (r) {
            if (!r || r.ok === false) { clear(box.body); add(box.body, h('p', { 'class': 'am-error-text', role: 'alert', text: errMsg(r) })); return; }
            draw(r);
        });
    }

    /** Back from a provider (`?connect=ok|failed&driver=...`): say how it went and carry on with the form. */
    function backFromProvider(q) {
        var ok = q.connect === 'ok';
        var said = h('div', { 'class': 'am-alert ' + (ok ? 'am-alert-ok' : 'am-alert-error'), role: ok ? 'status' : 'alert', text: q.message || '' });
        announce(q.message || '');
        navigate('mounts');
        var mount = q.mount ? mountByUuid(q.mount) : null;
        if (mount) { mountDialog(mount); }
        else if (CONNECT_FIELD[q.driver] && driverById(q.driver)) { mountDialog(null, q.driver, true); }
        // In the form when one opened, since it covers the page.
        var form = modalStack[modalStack.length - 1];
        if (form) { form.body.insertBefore(said, form.body.firstChild); } else { add(clear($('am-page-error')), said); }
    }
@endverbatim
