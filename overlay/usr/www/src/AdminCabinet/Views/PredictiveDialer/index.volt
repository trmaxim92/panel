<div class="ss-pd-page">
<script>$('body').addClass('ss-pd-route');</script>
    <div class="ss-pd-head">
        <div class="ss-pd-ico"><i class="phone volume icon"></i></div>
        <div class="ss-pd-head-main">
            <h1>Предиктивный прозвон</h1>
            <p>Кампании: информатор, робот или сразу менеджер. База, расписание и коэффициент набора.</p>
        </div>
        <button type="button" class="ui primary button" id="ss-pd-add-campaign">
            <i class="plus icon"></i> Добавить компанию
        </button>
    </div>

    {% if !moduleReady %}
    <div class="ui warning message">
        Модуль dialer ещё не установлен в контейнере.
    </div>
    {% endif %}

    <div class="ss-pd-statusline" id="ss-pd-global-status">
        <span class="ss-pd-pill {% if status['worker_pid'] %}is-ok{% else %}is-muted{% endif %}" id="ss-pd-worker">
            Воркер: <strong id="ss-pd-wpid">{% if status['worker_pid'] %}{{ status['worker_pid'] }}{% else %}выкл{% endif %}</strong>
        </span>
        <span class="ss-pd-pill {% if status['free_agents'] > 0 %}is-ok{% else %}is-bad{% endif %}" id="ss-pd-agents">
            Свободных: <strong id="ss-pd-free">{% if status['free_agents'] === null %}—{% else %}{{ status['free_agents'] }}{% endif %}</strong>
        </span>
        {% if status['ami_error'] %}
        <span class="ss-pd-pill is-bad" id="ss-pd-ami">AMI: {{ status['ami_error'] }}</span>
        {% else %}
        <span class="ss-pd-pill is-ok" id="ss-pd-ami">AMI: ок</span>
        {% endif %}
        {% if status['campaign_paused'] %}
        <span class="ss-pd-pill is-bad" id="ss-pd-pause">Пауза: набор остановлен</span>
        {% endif %}
        <button type="button" class="ui mini button" id="ss-pd-refresh"><i class="sync icon"></i></button>
        <button type="button" class="ui mini positive button" id="ss-pd-start"><i class="play icon"></i> Воркер</button>
        <button type="button" class="ui mini negative button" id="ss-pd-stop"><i class="stop icon"></i></button>
    </div>

    <div class="ss-pd-campaigns" id="ss-pd-campaigns">
        {% if campaigns is empty %}
        <div class="ss-pd-empty" id="ss-pd-empty">
            <h3>Пока нет кампаний</h3>
            <p>Нажмите «Добавить компанию» — мастер настроит тип звонка, базу, расписание и очередь.</p>
        </div>
        {% else %}
        {% for c in campaigns %}
        <article class="ss-pd-camp" data-id="{{ c['id'] }}" title="Открыть статистику">
            <div class="ss-pd-camp-top">
                <div>
                    <h3>{{ c['name'] }}</h3>
                    <div class="ss-pd-camp-meta">
                        <span class="ss-pd-tag">{{ c['mode'] }}</span>
                        <span class="ss-pd-tag ss-pd-tag-{{ c['status'] }}">{{ c['status'] }}</span>
                        {% if c['in_schedule'] %}<span class="ss-pd-tag is-ok">в окне</span>{% else %}<span class="ss-pd-tag">вне окна</span>{% endif %}
                        <span class="ss-pd-muted">{{ c['queue'] }}</span>
                    </div>
                </div>
                <div class="ss-pd-camp-actions">
                    <button type="button" class="ui mini button ss-pd-camp-stats" data-id="{{ c['id'] }}">Статистика</button>
                    <button type="button" class="ui mini button ss-pd-camp-edit" data-id="{{ c['id'] }}">Изменить</button>
                    {% if c['status'] != 'running' %}
                    <button type="button" class="ui mini positive button ss-pd-camp-run" data-id="{{ c['id'] }}">Запустить</button>
                    {% else %}
                    <button type="button" class="ui mini button ss-pd-camp-pause" data-id="{{ c['id'] }}">Пауза</button>
                    {% endif %}
                    <button type="button" class="ui mini button ss-pd-camp-del" data-id="{{ c['id'] }}">Удалить</button>
                </div>
            </div>
            <div class="ss-pd-camp-stats">
                <span>Всего <b>{{ c['leads_total']|default(0) }}</b></span>
                <span>Новые <b>{{ c['leads']['new']|default(0) }}</b></span>
                <span>Набор <b>{{ c['leads']['dialing']|default(0) }}</b></span>
                <span>Соед. <b>{{ c['leads']['connected']|default(0) }}</b></span>
                <span>Готово <b>{{ c['leads']['completed']|default(0) }}</b></span>
                <span>Ratio <b>{{ c['dial_ratio'] }}</b></span>
            </div>
        </article>
        {% endfor %}
        {% endif %}
    </div>

    <div class="ss-pd-card ss-pd-card-soft">
        <h3 class="ss-pd-h3">Стоп-лист</h3>
        <textarea id="ss-pd-dnc-phones" rows="2" placeholder="79001234567"></textarea>
        <div class="ss-pd-actions">
            <button type="button" class="ui button" id="ss-pd-dnc-add"><i class="ban icon"></i> В стоп-лист</button>
            <span class="ss-pd-muted">В списке: <strong id="ss-pd-dnc-count">{{ status['dnc_count']|default(0) }}</strong></span>
        </div>
    </div>
</div>

{# ── Wizard modal ─────────────────────────────────────────────── #}
<div class="ss-pd-wiz-backdrop" id="ss-pd-wiz" hidden>
    <div class="ss-pd-wiz" role="dialog" aria-modal="true">
        <div class="ss-pd-wiz-head">
            <div>
                <h2 id="ss-pd-wiz-title">Новая компания</h2>
                <p class="ss-pd-wiz-sub" id="ss-pd-wiz-sub">Шаг 1 из 4 — тип кампании</p>
            </div>
            <button type="button" class="ss-pd-wiz-close" id="ss-pd-wiz-close" aria-label="Закрыть">&times;</button>
        </div>
        <ol class="ss-pd-steps">
            <li class="is-active" data-step="1">Тип</li>
            <li data-step="2">База</li>
            <li data-step="3">Расписание</li>
            <li data-step="4">Настройки</li>
        </ol>

        <div class="ss-pd-wiz-body">
            <section class="ss-pd-step" data-step="1">
                <label class="ss-pd-label">Название компании</label>
                <input type="text" id="wiz-name" class="ss-pd-input" placeholder="Например: Продажи — март" maxlength="120">
                <label class="ss-pd-label" style="margin-top:14px">Кто обрабатывает ответ</label>
                <div class="ss-pd-mode-grid">
                    <button type="button" class="ss-pd-mode" data-mode="informant">
                        <strong>Автоинформатор</strong>
                        <span>Проигрывает сообщение и завершает звонок</span>
                    </button>
                    <button type="button" class="ss-pd-mode" data-mode="robot">
                        <strong>Робот → менеджер</strong>
                        <span>AMD/робот, живого клиента переводит в очередь</span>
                    </button>
                    <button type="button" class="ss-pd-mode is-on" data-mode="manager">
                        <strong>Сразу менеджер</strong>
                        <span>При ответе клиента — сразу в очередь</span>
                    </button>
                </div>
            </section>

            <section class="ss-pd-step" data-step="2" hidden>
                <label class="ss-pd-label" id="wiz-base-label">База номеров (CSV или XLSX)</label>
                <input type="file" id="wiz-file" accept=".csv,.txt,.xlsx,.xls,text/csv">
                <p class="ss-pd-hint" id="wiz-base-hint">Столбцы: phone или phone,name. После выбора файла — предпросмотр. Номера, с которыми уже состоялся разговор, повторно не добавляются.</p>
                <div id="wiz-phones-wrap" hidden>
                    <label class="ss-pd-label">Или вставьте номера</label>
                    <textarea id="wiz-phones" class="ss-pd-input" rows="3" placeholder="79001234567&#10;79007654321"></textarea>
                </div>
                <div class="ss-pd-preview-meta" id="wiz-preview-meta"></div>
                <div class="ss-pd-table-wrap">
                    <table class="ui celled compact table" id="wiz-preview">
                        <thead><tr><th>Номер</th><th>Имя</th></tr></thead>
                        <tbody></tbody>
                    </table>
                </div>
            </section>

            <section class="ss-pd-step" data-step="3" hidden>
                <label class="ss-pd-label">Дни прозвона</label>
                <div class="ss-pd-days" id="wiz-days">
                    <label><input type="checkbox" value="1" checked> Пн</label>
                    <label><input type="checkbox" value="2" checked> Вт</label>
                    <label><input type="checkbox" value="3" checked> Ср</label>
                    <label><input type="checkbox" value="4" checked> Чт</label>
                    <label><input type="checkbox" value="5" checked> Пт</label>
                    <label><input type="checkbox" value="6"> Сб</label>
                    <label><input type="checkbox" value="7"> Вс</label>
                </div>
                <div class="ss-pd-two">
                    <div>
                        <label class="ss-pd-label">С</label>
                        <input type="time" id="wiz-start" class="ss-pd-input" value="09:00">
                    </div>
                    <div>
                        <label class="ss-pd-label">До</label>
                        <input type="time" id="wiz-end" class="ss-pd-input" value="20:00">
                    </div>
                </div>
                <p class="ss-pd-hint">Часовой пояс: Europe/Moscow. Вне окна воркер не набирает эту кампанию.</p>
            </section>

            <section class="ss-pd-step" data-step="4" hidden>
                <div class="ss-pd-two">
                    <div>
                        <label class="ss-pd-label">Очередь менеджеров</label>
                        <select id="wiz-queue" class="ui dropdown ss-pd-input">
                            {% for q in queues %}
                            <option value="{{ q['uniqid'] }}"{% if cfg['queue'] == q['uniqid'] %} selected{% endif %}>
                                {{ q['name'] }} ({{ q['extension'] }})
                            </option>
                            {% endfor %}
                        </select>
                    </div>
                    <div>
                        <label class="ss-pd-label">Коэффициент набора</label>
                        <input type="number" id="wiz-ratio" class="ss-pd-input" min="1" max="5" step="0.1" value="1.0">
                    </div>
                </div>
                <label class="ss-pd-label">Менеджеры в очереди</label>
                <div class="ss-pd-members" id="wiz-members"><span class="ss-pd-muted">Выберите очередь…</span></div>
                <div class="ss-pd-two">
                    <div>
                        <label class="ss-pd-label">Одновременных</label>
                        <input type="number" id="wiz-maxc" class="ss-pd-input" min="1" max="20" value="3">
                    </div>
                    <div>
                        <label class="ss-pd-label">Попыток</label>
                        <input type="number" id="wiz-attempts" class="ss-pd-input" min="1" max="10" value="3">
                    </div>
                </div>
                <div class="ss-pd-two">
                    <div>
                        <label class="ss-pd-label">Пауза повтора (мин)</label>
                        <input type="number" id="wiz-retry" class="ss-pd-input" min="1" max="1440" value="30">
                    </div>
                    <div>
                        <label class="ss-pd-label">Постобработка (сек)</label>
                        <input type="number" id="wiz-wrapup" class="ss-pd-input" min="0" max="600" value="3">
                    </div>
                </div>
                <div class="ss-pd-two">
                    <div>
                        <label class="ss-pd-label">АОН — им выбирается транк</label>
                        <select id="wiz-cid" class="ui dropdown ss-pd-input">
                            <option value="79016206510"{% if cfg['caller_id'] == '79016206510' %} selected{% endif %}>79016206510 — Поддержка</option>
                            <option value="79016201419"{% if cfg['caller_id'] == '79016201419' %} selected{% endif %}>79016201419 — Продажи</option>
                        </select>
                    </div>
                    <div>
                        <label class="ss-pd-label">Имя АОН</label>
                        <input type="text" id="wiz-cname" class="ss-pd-input" value="{{ cfg['caller_name'] }}">
                    </div>
                </div>
                <label class="ss-pd-check"><input type="checkbox" id="wiz-amd"> AMD — отсекать автоответчики</label>
            </section>
        </div>

        <div class="ss-pd-wiz-foot">
            <button type="button" class="ui button" id="ss-pd-wiz-prev" disabled>Назад</button>
            <div class="ss-pd-wiz-foot-right">
                <button type="button" class="ui button" id="ss-pd-wiz-cancel">Отмена</button>
                <button type="button" class="ui primary button" id="ss-pd-wiz-next">Далее</button>
            </div>
        </div>
    </div>
</div>

{# ── Campaign statistics modal ─────────────────────────────── #}
<div class="ss-pd-wiz-backdrop" id="ss-pd-stats" hidden>
    <div class="ss-pd-wiz ss-pd-stats" role="dialog" aria-modal="true">
        <div class="ss-pd-wiz-head">
            <div>
                <h2 id="ss-pd-stats-title">Статистика кампании</h2>
                <p class="ss-pd-wiz-sub">АО — автоответчик, НДЗ — недозвон/ошибка/повтор</p>
            </div>
            <button type="button" class="ss-pd-wiz-close" id="ss-pd-stats-close" aria-label="Закрыть">&times;</button>
        </div>
        <div class="ss-pd-wiz-body">
            <div class="ss-pd-stats-cards">
                <div class="ss-pd-stat"><span>Всего</span><b id="ss-pd-st-total">0</b></div>
                <div class="ss-pd-stat"><span>АО</span><b id="ss-pd-st-amd">0</b></div>
                <div class="ss-pd-stat"><span>НДЗ</span><b id="ss-pd-st-ndz">0</b></div>
                <div class="ss-pd-stat"><span>Разговоры</span><b id="ss-pd-st-talk">0</b></div>
            </div>

            <div class="ss-pd-two">
                <div>
                    <label class="ss-pd-label">С даты</label>
                    <input type="date" id="ss-pd-st-from" class="ss-pd-input">
                </div>
                <div>
                    <label class="ss-pd-label">По дату</label>
                    <input type="date" id="ss-pd-st-to" class="ss-pd-input">
                </div>
            </div>

            <label class="ss-pd-label" style="margin-top:12px">Что включить в таблицу и CSV</label>
            <div class="ss-pd-st-filters" id="ss-pd-st-statuses">
                <label class="ss-pd-check" title="Автоответчик / голосовая почта"><input type="checkbox" value="amd" checked> АО</label>
                <label class="ss-pd-check" title="Недозвон, ошибка набора или ожидание повтора"><input type="checkbox" value="ndz" checked> НДЗ</label>
                <label class="ss-pd-check" title="Состоявшийся разговор"><input type="checkbox" value="talk" checked> Разговоры</label>
            </div>

            <label class="ss-pd-label" style="margin-top:12px">Поиск по номеру или имени</label>
            <input type="text" id="ss-pd-st-q" class="ss-pd-input" placeholder="79001234567 или Иван">

            <div class="ss-pd-actions">
                <button type="button" class="ui primary button" id="ss-pd-st-apply">Применить</button>
                <button type="button" class="ui button" id="ss-pd-st-reset">Сбросить</button>
                <button type="button" class="ui button" id="ss-pd-st-export"><i class="download icon"></i> Экспорт CSV</button>
            </div>
            <p class="ss-pd-muted" id="ss-pd-st-meta"></p>
            <div class="ss-pd-table-wrap ss-pd-st-table">
                <table class="ui celled compact table">
                    <thead><tr><th>Номер</th><th>Имя</th><th>Статус</th><th>Попыток</th><th>Оператор</th><th>Обновлён</th></tr></thead>
                    <tbody id="ss-pd-st-rows"></tbody>
                </table>
            </div>
        </div>
        <div class="ss-pd-wiz-foot">
            <span class="ss-pd-muted">Данные по текущей базе кампании</span>
            <div class="ss-pd-wiz-foot-right">
                <button type="button" class="ui button" id="ss-pd-st-close">Закрыть</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
  var base = globalRootUrl + 'predictive-dialer/';
  var modeLabels = { informant: 'Информатор', robot: 'Робот', manager: 'Менеджер' };
  var statusLabels = {
    draft: 'черновик', ready: 'готова', running: 'идёт', paused: 'пауза', archived: 'архив'
  };
  var leadStatusLabels = {
    new: 'Новый', dialing: 'Набор', connected: 'Разговор', completed: 'Разговор (завершён)',
    noanswer: 'Недозвон', failed: 'Ошибка', retry: 'Повтор', amd: 'АО', dnc: 'Стоп-лист'
  };
  var stat = { campaignId: 0 };
  var wiz = {
    step: 1,
    mode: 'manager',
    file: null,
    previewOk: false,
    editId: 0,
    members: null
  };

  function toastOk(msg) {
    if (window.UserMessage && UserMessage.showInformation) UserMessage.showInformation(msg);
    else alert(msg);
  }
  function toastErr(msg) {
    if (window.UserMessage && UserMessage.showError) UserMessage.showError(msg);
    else alert(msg);
  }
  function post(action, data, $btn) {
    if ($btn) $btn.addClass('loading disabled');
    return $.post(base + action, data || {}, null, 'json')
      .always(function () { if ($btn) $btn.removeClass('loading disabled'); });
  }

  function paintCampaigns(list) {
    var $box = $('#ss-pd-campaigns');
    if (!list || !list.length) {
      $box.html('<div class="ss-pd-empty" id="ss-pd-empty"><h3>Пока нет кампаний</h3><p>Нажмите «Добавить компанию».</p></div>');
      return;
    }
    var html = list.map(function (c) {
      var leads = c.leads || {};
      var statsBtn = '<button type="button" class="ui mini button ss-pd-camp-stats" data-id="'+c.id+'">Статистика</button>';
      var editBtn = '<button type="button" class="ui mini button ss-pd-camp-edit" data-id="'+c.id+'">Изменить</button>';
      var runBtn = c.status !== 'running'
        ? '<button type="button" class="ui mini positive button ss-pd-camp-run" data-id="'+c.id+'">Запустить</button>'
        : '<button type="button" class="ui mini button ss-pd-camp-pause" data-id="'+c.id+'">Пауза</button>';
      return '<article class="ss-pd-camp" data-id="'+c.id+'" title="Открыть статистику">' +
        '<div class="ss-pd-camp-top"><div><h3></h3><div class="ss-pd-camp-meta">' +
        '<span class="ss-pd-tag">'+(modeLabels[c.mode]||c.mode)+'</span>' +
        '<span class="ss-pd-tag ss-pd-tag-'+c.status+'">'+(statusLabels[c.status]||c.status)+'</span>' +
        (c.in_schedule ? '<span class="ss-pd-tag is-ok">в окне</span>' : '<span class="ss-pd-tag">вне окна</span>') +
        '<span class="ss-pd-muted">'+(c.queue||'')+'</span></div></div>' +
        '<div class="ss-pd-camp-actions">'+statsBtn+editBtn+runBtn+
        '<button type="button" class="ui mini button ss-pd-camp-del" data-id="'+c.id+'">Удалить</button></div></div>' +
        '<div class="ss-pd-camp-stats">' +
        '<span>Всего <b>'+(c.leads_total||0)+'</b></span>' +
        '<span>Новые <b>'+(leads.new||0)+'</b></span>' +
        '<span>Набор <b>'+(leads.dialing||0)+'</b></span>' +
        '<span>Соед. <b>'+(leads.connected||0)+'</b></span>' +
        '<span>Готово <b>'+(leads.completed||0)+'</b></span>' +
        '<span>Ratio <b>'+(c.dial_ratio||1)+'</b></span></div></article>';
    }).join('');
    $box.html(html);
    list.forEach(function (c) {
      $box.find('.ss-pd-camp[data-id="'+c.id+'"] h3').text(c.name || '');
    });
  }

  function paintStatus(s) {
    if (!s) return;
    $('#ss-pd-free').text(s.free_agents == null ? '—' : s.free_agents);
    $('#ss-pd-wpid').text(s.worker_pid || 'выкл');
    $('#ss-pd-dnc-count').text(s.dnc_count || 0);
    $('#ss-pd-agents').toggleClass('is-ok', s.free_agents > 0).toggleClass('is-bad', !(s.free_agents > 0));
    $('#ss-pd-worker').toggleClass('is-ok', !!s.worker_pid).toggleClass('is-muted', !s.worker_pid);
    if (s.ami_error) $('#ss-pd-ami').attr('class','ss-pd-pill is-bad').text('AMI: ' + s.ami_error);
    else $('#ss-pd-ami').attr('class','ss-pd-pill is-ok').text('AMI: ок');
    if (s.campaigns) paintCampaigns(s.campaigns);
  }

  function refresh() {
    $.getJSON(base + 'status', function (res) {
      if (res && res.data) paintStatus(res.data);
    });
  }

  function setWizardMode(mode) {
    mode = mode || 'manager';
    wiz.mode = mode;
    $('.ss-pd-mode').removeClass('is-on').filter('[data-mode="'+mode+'"]').addClass('is-on');
    if (mode === 'robot') $('#wiz-amd').prop('checked', true);
  }

  function openWiz() {
    wiz.step = 1; wiz.mode = 'manager'; wiz.file = null; wiz.previewOk = false;
    wiz.editId = 0; wiz.members = null;
    $('#ss-pd-wiz-title').text('Новая компания');
    $('#wiz-base-label').text('База номеров (CSV или XLSX)');
    $('#wiz-base-hint').text('Столбцы: phone или phone,name. После выбора файла — предпросмотр. Номера, с которыми уже состоялся разговор, повторно не добавляются.');
    $('#wiz-phones-wrap').prop('hidden', true);
    $('#wiz-phones').val('');
    $('#wiz-name').val('');
    $('#wiz-file').val('');
    $('#wiz-preview tbody').empty();
    $('#wiz-preview-meta').text('');
    $('#wiz-days input').prop('checked', false).filter('[value="1"],[value="2"],[value="3"],[value="4"],[value="5"]').prop('checked', true);
    $('#wiz-start').val('09:00');
    $('#wiz-end').val('20:00');
    $('#wiz-ratio').val('1.0');
    $('#wiz-maxc').val('3');
    $('#wiz-attempts').val('3');
    $('#wiz-retry').val('30');
    $('#wiz-wrapup').val('3');
    $('#wiz-cname').val(wiz.defaults ? wiz.defaults.cname : '');
    $('#wiz-amd').prop('checked', false);
    setWizardMode('manager');
    wiz.suppressMembersLoad = true;
    if (wiz.defaults) {
      $('#wiz-queue').dropdown('set selected', wiz.defaults.queue);
      $('#wiz-cid').dropdown('set selected', wiz.defaults.cid);
    }
    wiz.suppressMembersLoad = false;
    $('#ss-pd-wiz').prop('hidden', false);
    $('body').addClass('ss-pd-wiz-open');
    showStep(1);
    loadMembers();
  }
  function closeWiz() {
    $('#ss-pd-wiz').prop('hidden', true);
    $('body').removeClass('ss-pd-wiz-open');
  }
  function openEdit(id) {
    $.getJSON(base + 'campaignInfo', { id: id }, function (res) {
      if (!res || !res.success || !res.data || !res.data.campaign) {
        toastErr((res && res.message) || 'Кампания не найдена');
        return;
      }
      var c = res.data.campaign;
      var schedule = c.schedule || {};
      var days = schedule.days || [];
      if (!days.length) days = [1, 2, 3, 4, 5];
      wiz.editId = Number(id);
      wiz.file = null;
      wiz.previewOk = false;
      wiz.members = Array.isArray(c.members) ? c.members.map(String) : [];
      $('#ss-pd-wiz-title').text('Редактирование: ' + (c.name || ('#' + id)));
      $('#wiz-base-label').text('Добавить контакты (CSV или XLSX) — необязательно');
      $('#wiz-base-hint').text('Текущая база сохранится. Новые номера добавятся в кампанию; уже поговорившие пропускаются.');
      $('#wiz-phones-wrap').prop('hidden', false);
      $('#wiz-phones').val('');
      $('#wiz-name').val(c.name || '');
      $('#wiz-file').val('');
      $('#wiz-preview tbody').empty();
      $('#wiz-preview-meta').text('');
      $('#wiz-days input').prop('checked', false);
      days.forEach(function (d) {
        $('#wiz-days input[value="' + String(d) + '"]').prop('checked', true);
      });
      $('#wiz-start').val(schedule.start || '09:00');
      $('#wiz-end').val(schedule.end || '20:00');
      $('#wiz-ratio').val(c.dial_ratio != null ? c.dial_ratio : 1.0);
      $('#wiz-maxc').val(c.max_concurrent != null ? c.max_concurrent : 3);
      $('#wiz-attempts').val(c.max_attempts != null ? c.max_attempts : 3);
      $('#wiz-retry').val(c.retry_delay_minutes != null ? c.retry_delay_minutes : 30);
      $('#wiz-wrapup').val(c.wrapup_seconds != null ? c.wrapup_seconds : 3);
      $('#wiz-cname').val(c.caller_name || '');
      $('#wiz-amd').prop('checked', !!Number(c.amd_enabled));
      setWizardMode(c.mode || 'manager');
      var cid = c.caller_id || (wiz.defaults ? wiz.defaults.cid : '');
      if (cid) {
        var $cid = $('#wiz-cid');
        if (!$cid.find('option[value="' + cid + '"]').length) {
          $cid.append('<option value="' + cid + '">' + cid + '</option>');
        }
        $cid.dropdown('set selected', String(cid));
      }
      wiz.suppressMembersLoad = true;
      $('#wiz-queue').dropdown('set selected', c.queue || '');
      wiz.suppressMembersLoad = false;
      $('#ss-pd-wiz').prop('hidden', false);
      $('body').addClass('ss-pd-wiz-open');
      showStep(1);
      setTimeout(function () {
        if (!$('#wiz-members input').length) loadMembers();
      }, 150);
    }).fail(function () {
      toastErr('Не удалось получить кампанию');
    });
  }
  function showStep(n) {
    wiz.step = n;
    $('.ss-pd-step').attr('hidden', true).filter('[data-step="'+n+'"]').prop('hidden', false);
    $('.ss-pd-steps li').removeClass('is-active is-done');
    $('.ss-pd-steps li').each(function () {
      var s = Number($(this).data('step'));
      if (s < n) $(this).addClass('is-done');
      if (s === n) $(this).addClass('is-active');
    });
    var titles = {
      1: 'Шаг 1 из 4 — тип кампании',
      2: 'Шаг 2 из 4 — база номеров',
      3: 'Шаг 3 из 4 — дни и время',
      4: 'Шаг 4 из 4 — настройки прозвона'
    };
    if (wiz.editId && n === 2) titles[2] = 'Шаг 2 из 4 — добавить контакты';
    $('#ss-pd-wiz-sub').text(titles[n] || '');
    $('#ss-pd-wiz-prev').prop('disabled', n === 1);
    $('#ss-pd-wiz-next').text(n === 4 ? (wiz.editId ? 'Сохранить' : 'Создать кампанию') : 'Далее');
  }

  function loadMembers() {
    if (wiz.suppressMembersLoad) return;
    var q = $('#wiz-queue').val();
    if (!q) return;
    $.getJSON(base + 'queueMembers', { queue: q }, function (res) {
      var list = (res && res.data && res.data.members) || [];
      if (!list.length) {
        $('#wiz-members').html('<span class="ss-pd-muted">В очереди нет участников</span>');
        wiz.members = null;
        return;
      }
      $('#wiz-members').html(list.map(function (m) {
        return '<label class="ss-pd-member"><input type="checkbox" value="'+m.extension+'" checked> ' +
          $('<div/>').text(m.name + ' · ' + m.extension).html() + '</label>';
      }).join(''));
      if (wiz.members !== null) {
        var wanted = wiz.members.map(String);
        $('#wiz-members input').prop('checked', false);
        $('#wiz-members input').each(function () {
          if (wanted.indexOf(String(this.value)) !== -1) this.checked = true;
        });
        wiz.members = null;
      }
    });
  }

  function validateStep(n) {
    if (n === 1) {
      if (!$.trim($('#wiz-name').val())) { toastErr('Укажите название'); return false; }
      return true;
    }
    if (n === 2) {
      if (wiz.editId) {
        if (wiz.file && !wiz.previewOk) { toastErr('Дождитесь предпросмотра или исправьте файл'); return false; }
        return true;
      }
      if (!wiz.file) { toastErr('Загрузите CSV или XLSX'); return false; }
      if (!wiz.previewOk) { toastErr('Дождитесь предпросмотра или исправьте файл'); return false; }
      return true;
    }
    if (n === 3) {
      if (!$('#wiz-days input:checked').length) { toastErr('Выберите хотя бы один день'); return false; }
      return true;
    }
    if (n === 4) {
      if (!$('#wiz-queue').val()) { toastErr('Выберите очередь'); return false; }
      return true;
    }
    return true;
  }

  function submitCampaign($btn) {
    var days = [];
    $('#wiz-days input:checked').each(function () { days.push(Number(this.value)); });
    var members = [];
    $('#wiz-members input:checked').each(function () { members.push(String(this.value)); });
    var fd = new FormData();
    if (wiz.editId) fd.append('id', wiz.editId);
    fd.append('name', $('#wiz-name').val());
    fd.append('mode', wiz.mode);
    fd.append('queue', $('#wiz-queue').val());
    fd.append('members', JSON.stringify(members));
    fd.append('schedule', JSON.stringify({
      days: days,
      start: $('#wiz-start').val() || '09:00',
      end: $('#wiz-end').val() || '20:00',
      timezone: 'Europe/Moscow'
    }));
    fd.append('dial_ratio', $('#wiz-ratio').val());
    fd.append('max_concurrent', $('#wiz-maxc').val());
    fd.append('max_attempts', $('#wiz-attempts').val());
    fd.append('retry_delay_minutes', $('#wiz-retry').val());
    fd.append('wrapup_seconds', $('#wiz-wrapup').val());
    fd.append('caller_id', $('#wiz-cid').val());
    fd.append('caller_name', $('#wiz-cname').val());
    fd.append('amd_enabled', $('#wiz-amd').is(':checked') ? '1' : '0');
    var phones = $.trim($('#wiz-phones').val());
    if (phones) fd.append('phones', phones);
    if (wiz.file) fd.append('file', wiz.file);
    $btn.addClass('loading disabled');
    $.ajax({
      url: base + (wiz.editId ? 'updateCampaign' : 'createCampaign'),
      method: 'POST',
      data: fd,
      processData: false,
      contentType: false,
      dataType: 'json'
    }).done(function (res) {
      if (res && res.success) {
        toastOk(res.message || (wiz.editId ? 'Сохранено' : 'Создано'));
        closeWiz();
        if (res.data && res.data.campaigns) paintCampaigns(res.data.campaigns);
        if (res.data && res.data.status) paintStatus(res.data.status);
        else refresh();
      } else toastErr((res && res.message) || 'Ошибка');
    }).fail(function () { toastErr('Ошибка запроса'); })
      .always(function () { $btn.removeClass('loading disabled'); });
  }

  function statsGroups() {
    var out = [];
    $('#ss-pd-st-statuses input:checked').each(function () { out.push(this.value); });
    return out;
  }
  function openStats(id, name) {
    stat.campaignId = Number(id) || 0;
    if (!stat.campaignId) return;
    $('#ss-pd-stats-title').text('Статистика: ' + (name || ('#' + id)));
    $('#ss-pd-st-from, #ss-pd-st-to, #ss-pd-st-q').val('');
    $('#ss-pd-st-statuses input').prop('checked', true);
    $('#ss-pd-stats').prop('hidden', false);
    $('body').addClass('ss-pd-wiz-open');
    loadStats();
  }
  function closeStats() {
    $('#ss-pd-stats').prop('hidden', true);
    $('body').removeClass('ss-pd-wiz-open');
  }
  function statsFilters() {
    return {
      id: stat.campaignId,
      statuses: JSON.stringify(statsGroups()),
      date_from: $('#ss-pd-st-from').val() || '',
      date_to: $('#ss-pd-st-to').val() || '',
      q: $.trim($('#ss-pd-st-q').val())
    };
  }
  function paintStats(data) {
    var s = (data && data.summary) || {};
    $('#ss-pd-st-total').text(s.total || 0);
    $('#ss-pd-st-amd').text(s.amd || 0);
    $('#ss-pd-st-ndz').text(s.ndz || 0);
    $('#ss-pd-st-talk').text(s.talk || 0);
    var rows = (data && data.rows) || [];
    var matched = (data && data.matched != null) ? data.matched : rows.length;
    $('#ss-pd-st-meta').text('Показано ' + rows.length + ' из ' + matched + ' по выбранным критериям');
    var html = rows.map(function (r) {
      return '<tr>' +
        '<td>' + esc(r.phone) + '</td>' +
        '<td>' + esc(r.name || '—') + '</td>' +
        '<td>' + esc(leadStatusLabels[r.status] || r.status) + '</td>' +
        '<td>' + esc(r.attempts || 0) + '</td>' +
        '<td>' + esc(r.agent_ext || '—') + '</td>' +
        '<td>' + esc(r.updated_at || '') + '</td>' +
        '</tr>';
    }).join('');
    $('#ss-pd-st-rows').html(html || '<tr><td colspan="6" class="ss-pd-muted">Нет данных</td></tr>');
  }
  function loadStats() {
    if (!stat.campaignId) return;
    if (!statsGroups().length) { toastErr('Выберите хотя бы одну группу'); return; }
    var data = statsFilters();
    data.limit = 200;
    post('campaignStats', data, $('#ss-pd-st-apply')).done(function (res) {
      if (!res || !res.success) { toastErr((res && res.message) || 'Ошибка'); return; }
      paintStats(res.data || {});
    }).fail(function () { toastErr('Ошибка запроса'); });
  }
  function csvCell(value) {
    return '"' + String(value == null ? '' : value).replace(/"/g, '""') + '"';
  }
  function stamp() {
    var d = new Date();
    var p = function (n) { return (n < 10 ? '0' : '') + n; };
    return d.getFullYear() + p(d.getMonth() + 1) + p(d.getDate()) + '-' + p(d.getHours()) + p(d.getMinutes());
  }
  function downloadCsv(text, filename) {
    var blob = new Blob(['\uFEFF' + text], { type: 'text/csv;charset=utf-8;' });
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
  }
  function exportStats() {
    if (!stat.campaignId) return;
    if (!statsGroups().length) { toastErr('Выберите хотя бы одну группу'); return; }
    var data = statsFilters();
    data.limit = 0;
    post('campaignStats', data, $('#ss-pd-st-export')).done(function (res) {
      if (!res || !res.success) { toastErr((res && res.message) || 'Ошибка'); return; }
      var rows = (res.data && res.data.rows) || [];
      if (!rows.length) { toastOk('Нет данных для экспорта'); return; }
      var lines = [[
        'ID', 'Телефон', 'Имя', 'Статус', 'Попыток', 'Оператор', 'Последняя ошибка',
        'Создан', 'Обновлён', 'Соединён', 'Завершён'
      ]];
      rows.forEach(function (r) {
        lines.push([
          r.id, r.phone, r.name || '', leadStatusLabels[r.status] || r.status,
          r.attempts || 0, r.agent_ext || '', r.last_error || '',
          r.created_at || '', r.updated_at || '', r.connected_at || '', r.completed_at || ''
        ]);
      });
      var csv = lines.map(function (line) {
        return line.map(csvCell).join(';');
      }).join('\r\n');
      downloadCsv(csv, 'campaign-' + stat.campaignId + '-' + stamp() + '.csv');
      toastOk('Экспортировано: ' + rows.length);
    }).fail(function () { toastErr('Ошибка экспорта'); });
  }

  function boot() {
    $('body').addClass('ss-pd-route');
    $('#page-header').hide();
    $('#wiz-queue').dropdown({ onChange: loadMembers });
    $('#wiz-cid').dropdown();
    wiz.defaults = {
      queue: $('#wiz-queue').val() || '',
      cid: $('#wiz-cid').val() || '',
      cname: $('#wiz-cname').val() || ''
    };

    $('#ss-pd-add-campaign').on('click', openWiz);
    $('#ss-pd-wiz-close, #ss-pd-wiz-cancel').on('click', closeWiz);
    $('#ss-pd-wiz').on('click', function (e) {
      if (e.target === this) closeWiz();
    });
    $('.ss-pd-mode').on('click', function () {
      setWizardMode($(this).data('mode'));
    });
    $('#ss-pd-wiz-prev').on('click', function () {
      if (wiz.step > 1) showStep(wiz.step - 1);
    });
    $('#ss-pd-wiz-next').on('click', function () {
      if (!validateStep(wiz.step)) return;
      if (wiz.step < 4) showStep(wiz.step + 1);
      else submitCampaign($(this));
    });

    $('#wiz-file').on('change', function () {
      var file = this.files && this.files[0];
      wiz.file = file || null;
      wiz.previewOk = false;
      $('#wiz-preview tbody').empty();
      $('#wiz-preview-meta').text('');
      if (!file) return;
      var fd = new FormData();
      fd.append('file', file);
      $('#wiz-preview-meta').text('Загрузка предпросмотра…');
      $.ajax({
        url: base + 'previewImport',
        method: 'POST',
        data: fd,
        processData: false,
        contentType: false,
        dataType: 'json'
      }).done(function (res) {
        if (!(res && res.success)) {
          toastErr((res && res.message) || 'Ошибка файла');
          $('#wiz-preview-meta').text('');
          return;
        }
        wiz.previewOk = (res.data && res.data.added) > 0;
        $('#wiz-preview-meta').text(res.message || '');
        var rows = ((res.data && res.data.preview) || []).map(function (r) {
          return '<tr><td>'+$('<div/>').text(r.phone).html()+'</td><td>'+$('<div/>').text(r.name||'—').html()+'</td></tr>';
        }).join('');
        $('#wiz-preview tbody').html(rows || '<tr><td colspan="2" class="ss-pd-muted">Нет валидных номеров</td></tr>');
      }).fail(function () {
        toastErr('Не удалось прочитать файл');
        $('#wiz-preview-meta').text('');
      });
    });

    $(document).on('click', '.ss-pd-camp-run', function () {
      post('setCampaignStatus', { id: $(this).data('id'), status: 'running' }, $(this)).done(function (res) {
        if (res && res.success) { toastOk(res.message); paintStatus(res.data && res.data.status ? res.data.status : { campaigns: res.data.campaigns }); refresh(); }
        else toastErr((res && res.message) || 'Ошибка');
      });
    });
    $(document).on('click', '.ss-pd-camp-pause', function () {
      post('setCampaignStatus', { id: $(this).data('id'), status: 'paused' }, $(this)).done(function (res) {
        if (res && res.success) { toastOk(res.message); if (res.data) { if (res.data.campaigns) paintCampaigns(res.data.campaigns); if (res.data.status) paintStatus(res.data.status); } }
        else toastErr((res && res.message) || 'Ошибка');
      });
    });
    $(document).on('click', '.ss-pd-camp-del', function () {
      if (!confirm('Удалить кампанию и её номера?')) return;
      post('deleteCampaign', { id: $(this).data('id') }, $(this)).done(function (res) {
        if (res && res.success) { toastOk(res.message); if (res.data && res.data.campaigns) paintCampaigns(res.data.campaigns); else refresh(); }
        else toastErr((res && res.message) || 'Ошибка');
      });
    });

    $(document).on('click', '.ss-pd-camp-stats', function (e) {
      e.preventDefault();
      e.stopPropagation();
      openStats($(this).data('id'), $(this).closest('.ss-pd-camp').find('h3').text());
    });
    $(document).on('click', '.ss-pd-camp-edit', function (e) {
      e.preventDefault();
      e.stopPropagation();
      openEdit($(this).data('id'));
    });
    $(document).on('click', '.ss-pd-camp', function (e) {
      if ($(e.target).closest('button, a, input, select, textarea').length) return;
      openStats($(this).data('id'), $(this).find('h3').text());
    });
    $('#ss-pd-stats-close, #ss-pd-st-close').on('click', closeStats);
    $('#ss-pd-stats').on('click', function (e) {
      if (e.target === this) closeStats();
    });
    $('#ss-pd-st-apply').on('click', loadStats);
    $('#ss-pd-st-reset').on('click', function () {
      $('#ss-pd-st-from, #ss-pd-st-to, #ss-pd-st-q').val('');
      $('#ss-pd-st-statuses input').prop('checked', true);
      loadStats();
    });
    $('#ss-pd-st-export').on('click', exportStats);

    $('#ss-pd-start').on('click', function () {
      post('workerStart', { lab: '0' }, $(this)).done(function (res) {
        if (res && res.success) toastOk(res.message); else toastErr((res && res.message) || 'Ошибка');
        refresh();
      });
    });
    $('#ss-pd-stop').on('click', function () {
      post('workerStop', {}, $(this)).done(function (res) {
        if (res && res.success) toastOk(res.message); else toastErr((res && res.message) || 'Ошибка');
        refresh();
      });
    });
    $('#ss-pd-dnc-add').on('click', function () {
      post('addDnc', { phones: $('#ss-pd-dnc-phones').val(), reason: 'ручной' }, $(this)).done(function (res) {
        if (res && res.success) { toastOk(res.message); $('#ss-pd-dnc-phones').val(''); refresh(); }
        else toastErr((res && res.message) || 'Ошибка');
      });
    });
    $('#ss-pd-refresh').on('click', refresh);
    setInterval(refresh, 5000);
  }
  if (window.jQuery) $(boot); else document.addEventListener('DOMContentLoaded', boot);
})();
</script>
