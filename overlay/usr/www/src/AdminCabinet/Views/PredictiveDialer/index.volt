<div class="ss-pd-page">
<script>$('body').addClass('ss-pd-route');</script>
    <div class="ss-pd-head">
        <div class="ss-pd-ico"><i class="phone volume icon"></i></div>
        <div>
            <h1>Предиктивный прозвон</h1>
            <p>Робот звонит клиенту; при ответе соединяет со свободным менеджером в очереди</p>
        </div>
    </div>

    {% if !moduleReady %}
    <div class="ui warning message">
        Модуль dialer ещё не установлен в контейнере. Выполните на хосте:
        <code>.\theme\predictive-dialer\install-dev.ps1</code>
    </div>
    {% endif %}

    <div class="ss-pd-stats" id="ss-pd-stats">
        <div class="ss-pd-stat"><span>Новые</span><b data-k="new">{{ status['leads']['new']|default(0) }}</b></div>
        <div class="ss-pd-stat"><span>Набор</span><b data-k="dialing">{{ status['leads']['dialing']|default(0) }}</b></div>
        <div class="ss-pd-stat"><span>Соединены</span><b data-k="connected">{{ status['leads']['connected']|default(0) }}</b></div>
        <div class="ss-pd-stat"><span>Завершены</span><b data-k="completed">{{ status['leads']['completed']|default(0) }}</b></div>
        <div class="ss-pd-stat"><span>Повтор</span><b data-k="retry">{{ status['leads']['retry']|default(0) }}</b></div>
        <div class="ss-pd-stat"><span>Автоответчик</span><b data-k="amd">{{ status['leads']['amd']|default(0) }}</b></div>
        <div class="ss-pd-stat"><span>Не ответил</span><b data-k="noanswer">{{ status['leads']['noanswer']|default(0) }}</b></div>
        <div class="ss-pd-stat"><span>Ошибка</span><b data-k="failed">{{ status['leads']['failed']|default(0) }}</b></div>
        <div class="ss-pd-stat"><span>Стоп-лист</span><b data-k="dnc">{{ status['leads']['dnc']|default(0) }}</b></div>
    </div>

    <div class="ss-pd-card">
        <div class="ss-pd-statusline">
            <span class="ss-pd-pill {% if status['free_agents'] > 0 %}is-ok{% else %}is-bad{% endif %}" id="ss-pd-agents">
                Свободных агентов:
                <strong id="ss-pd-free">{% if status['free_agents'] === null %}—{% else %}{{ status['free_agents'] }}{% endif %}</strong>
            </span>
            <span class="ss-pd-pill {% if status['worker_pid'] %}is-ok{% else %}is-muted{% endif %}" id="ss-pd-worker">
                Воркер:
                <strong id="ss-pd-wpid">{% if status['worker_pid'] %}{{ status['worker_pid'] }}{% else %}выкл{% endif %}</strong>
            </span>
            {% if status['ami_error'] %}
            <span class="ss-pd-pill is-bad" id="ss-pd-ami">AMI: {{ status['ami_error'] }}</span>
            {% else %}
            <span class="ss-pd-pill is-ok" id="ss-pd-ami">AMI: ок</span>
            {% endif %}
        </div>

        <h3 class="ss-pd-h3">Настройки</h3>
        <form id="ss-pd-cfg" class="ui form">
            <div class="two fields">
                <div class="field">
                    <label>Очередь менеджеров</label>
                    <select name="queue" id="ss-pd-queue" class="ui dropdown">
                        {% for q in queues %}
                        <option value="{{ q['uniqid'] }}"{% if cfg['queue'] == q['uniqid'] %} selected{% endif %}>
                            {{ q['name'] }} ({{ q['extension'] }}) — {{ q['uniqid'] }}
                        </option>
                        {% endfor %}
                    </select>
                </div>
                <div class="field">
                    <label>Одновременных звонков</label>
                    <input type="number" name="max_concurrent" id="ss-pd-max" min="1" max="10" value="{{ cfg['max_concurrent']|default(1) }}">
                </div>
            </div>
            <div class="three fields">
                <div class="field">
                    <label>Попыток на номер</label>
                    <input type="number" name="max_attempts" id="ss-pd-attempts" min="1" max="10" value="{{ cfg['max_attempts']|default(3) }}">
                </div>
                <div class="field">
                    <label>Пауза перед повтором (мин)</label>
                    <input type="number" name="retry_delay_minutes" id="ss-pd-retry" min="1" max="1440" value="{{ cfg['retry_delay_minutes']|default(30) }}">
                </div>
                <div class="field">
                    <label>Коэфф. набора (ratio)</label>
                    <input type="number" name="dial_ratio" id="ss-pd-ratio" min="1" max="5" step="0.1" value="{{ cfg['dial_ratio']|default(1) }}">
                </div>
            </div>
            <div class="three fields">
                <div class="field">
                    <label>АОН (Caller ID)</label>
                    <input type="text" name="caller_id" id="ss-pd-cid" value="{{ cfg['caller_id'] }}" placeholder="79016206510">
                </div>
                <div class="field">
                    <label>Имя на Caller ID</label>
                    <input type="text" name="caller_name" id="ss-pd-cname" value="{{ cfg['caller_name'] }}">
                </div>
                <div class="field">
                    <label>Таймаут гудков (мс)</label>
                    <input type="number" name="ring_timeout_ms" id="ss-pd-ring" value="{{ cfg['ring_timeout_ms']|default(35000) }}">
                </div>
            </div>
            <div class="field">
                <div class="ui checkbox">
                    <input type="checkbox" name="amd_enabled" id="ss-pd-amd" value="1"{% if cfg['amd_enabled'] %} checked{% endif %}>
                    <label>AMD — отсекать автоответчики (не переводить на менеджера)</label>
                </div>
            </div>
            <div class="field">
                <div class="ui checkbox">
                    <input type="checkbox" name="lab_mode" id="ss-pd-lab" value="1"{% if cfg['lab_mode'] %} checked{% endif %}>
                    <label>Лабораторный режим (без PSTN: фейковый клиент → очередь)</label>
                </div>
            </div>
            <div class="field">
                <div class="ui checkbox">
                    <input type="checkbox" name="campaign_paused" id="ss-pd-pause" value="1"{% if cfg['campaign_paused'] %} checked{% endif %}>
                    <label>Пауза кампании (воркер не набирает новые номера)</label>
                </div>
            </div>
            <button type="submit" class="ui primary button" id="ss-pd-save"><i class="save icon"></i> Сохранить настройки</button>
        </form>
    </div>

    <div class="ss-pd-card">
        <h3 class="ss-pd-h3">Кампания</h3>
        <div class="field">
            <label>Номера клиентов</label>
            <textarea id="ss-pd-phones" rows="4" placeholder="79001234567&#10;79007654321"></textarea>
        </div>
        <div class="field">
            <label>Импорт CSV (столбец phone или phone,name)</label>
            <input type="file" id="ss-pd-csv" accept=".csv,.txt,text/csv,text/plain">
        </div>
        <div class="ss-pd-actions">
            <button type="button" class="ui primary button" id="ss-pd-add"><i class="plus icon"></i> Добавить номера</button>
            <button type="button" class="ui button" id="ss-pd-import"><i class="upload icon"></i> Импорт CSV</button>
            <button type="button" class="ui button" id="ss-pd-lab-setup"><i class="flask icon"></i> Подготовить лабораторию</button>
            <button type="button" class="ui button" id="ss-pd-lab-demo"><i class="play icon"></i> Тестовый звонок</button>
            <button type="button" class="ui positive button" id="ss-pd-start"><i class="play icon"></i> Запустить прозвон</button>
            <button type="button" class="ui button" id="ss-pd-start-lab"><i class="flask icon"></i> Запуск (лаборатория)</button>
            <button type="button" class="ui negative button" id="ss-pd-stop"><i class="stop icon"></i> Остановить</button>
            <button type="button" class="ui button" id="ss-pd-reset"><i class="undo icon"></i> Сбросить зависшие</button>
            <button type="button" class="ui button" id="ss-pd-requeue"><i class="redo icon"></i> Повторить неудачные</button>
            <button type="button" class="ui button" id="ss-pd-clear"><i class="trash icon"></i> Очистить архив</button>
            <button type="button" class="ui button" id="ss-pd-refresh"><i class="sync icon"></i> Обновить</button>
        </div>
        <p class="ss-pd-hint">
            Ratio 1.0 — progressive (1 звонок на свободного агента). Ratio &gt; 1 — predictive (запас линий).
            AMD отсекает автоответчики до перевода в очередь. Агенты очереди должны быть онлайн.
        </p>
    </div>

    <div class="ss-pd-card">
        <h3 class="ss-pd-h3">Стоп-лист (DNC)</h3>
        <p class="ss-pd-hint">Номера из стоп-листа не набираются. Активные лиды с этими номерами помечаются как «стоп-лист».</p>
        <div class="field">
            <label>Добавить номера</label>
            <textarea id="ss-pd-dnc-phones" rows="2" placeholder="79001234567"></textarea>
        </div>
        <div class="field">
            <label>Импорт стоп-листа CSV</label>
            <input type="file" id="ss-pd-dnc-csv" accept=".csv,.txt,text/csv,text/plain">
        </div>
        <div class="ss-pd-actions">
            <button type="button" class="ui button" id="ss-pd-dnc-add"><i class="ban icon"></i> В стоп-лист</button>
            <button type="button" class="ui button" id="ss-pd-dnc-import"><i class="upload icon"></i> Импорт DNC</button>
            <span class="ss-pd-muted">В списке: <strong id="ss-pd-dnc-count">{{ status['dnc_count']|default(0) }}</strong></span>
        </div>
        <table class="ui celled compact table" id="ss-pd-dnc-table" style="margin-top:12px">
            <thead><tr><th>Номер</th><th>Причина</th><th>Добавлен</th><th></th></tr></thead>
            <tbody>
            {% for d in status['dnc'] %}
            <tr>
                <td>{{ d['phone'] }}</td>
                <td class="ss-pd-muted">{{ d['reason'] }}</td>
                <td>{{ d['created_at'] }}</td>
                <td><button type="button" class="ui mini button ss-pd-dnc-del" data-phone="{{ d['phone'] }}">Удалить</button></td>
            </tr>
            {% endfor %}
            </tbody>
        </table>
    </div>

    <div class="ss-pd-card">
        <h3 class="ss-pd-h3">Журнал воркера</h3>
        <pre class="ss-pd-log" id="ss-pd-log">{{ status['worker_log'] }}</pre>
    </div>

    <div class="ss-pd-card">
        <h3 class="ss-pd-h3">Последние лиды</h3>
        <table class="ui celled compact table" id="ss-pd-table">
            <thead>
            <tr>
                <th>ID</th>
                <th>Номер</th>
                <th>Имя</th>
                <th>Статус</th>
                <th>Попытки</th>
                <th>Менеджер</th>
                <th>Обновлён</th>
                <th>Комментарий</th>
            </tr>
            </thead>
            <tbody>
            {% for r in status['recent'] %}
            <tr>
                <td>{{ r['id'] }}</td>
                <td>{{ r['phone'] }}</td>
                <td>{{ r['name'] }}</td>
                <td>{{ r['status'] }}</td>
                <td>{{ r['attempts'] }}</td>
                <td>{{ r['agent_ext'] }}</td>
                <td>{{ r['updated_at'] }}</td>
                <td class="ss-pd-muted">{{ r['last_error'] }}</td>
            </tr>
            {% endfor %}
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
  var base = globalRootUrl + 'predictive-dialer/';
  var statusLabels = {
    new: 'новый', dialing: 'набор', connected: 'соединён', retry: 'ожидает повтора',
    completed: 'завершён', noanswer: 'не ответил', failed: 'ошибка', amd: 'автоответчик', dnc: 'стоп-лист'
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
  function paint(s) {
    if (!s) return;
    ['new','dialing','connected','retry','amd','completed','noanswer','failed','dnc'].forEach(function (k) {
      var el = document.querySelector('#ss-pd-stats b[data-k="'+k+'"]');
      if (el) el.textContent = (s.leads && s.leads[k]) ? s.leads[k] : 0;
    });
    $('#ss-pd-free').text(s.free_agents == null ? '—' : s.free_agents);
    $('#ss-pd-wpid').text(s.worker_pid || 'выкл');
    $('#ss-pd-dnc-count').text(s.dnc_count || 0);
    $('#ss-pd-agents').toggleClass('is-ok', s.free_agents > 0).toggleClass('is-bad', !(s.free_agents > 0));
    $('#ss-pd-worker').toggleClass('is-ok', !!s.worker_pid).toggleClass('is-muted', !s.worker_pid);
    if (s.ami_error) {
      $('#ss-pd-ami').attr('class','ss-pd-pill is-bad').text('AMI: ' + s.ami_error);
    } else {
      $('#ss-pd-ami').attr('class','ss-pd-pill is-ok').text('AMI: ок');
    }
    var rows = (s.recent || []).map(function (r) {
      var st = statusLabels[r.status] || r.status;
      return '<tr><td>'+r.id+'</td><td>'+r.phone+'</td><td>'+(r.name||'—')+'</td><td>'+st+'</td><td>'+(r.attempts||0)+
        '</td><td>'+(r.agent_ext||'—')+'</td><td>'+(r.updated_at||'')+
        '</td><td class="ss-pd-muted">'+(r.last_error||'')+'</td></tr>';
    }).join('');
    $('#ss-pd-table tbody').html(rows || '<tr><td colspan="8" class="ss-pd-muted">Пока нет лидов</td></tr>');
    var dncRows = (s.dnc || []).map(function (d) {
      return '<tr><td>'+d.phone+'</td><td class="ss-pd-muted">'+(d.reason||'')+'</td><td>'+(d.created_at||'')+
        '</td><td><button type="button" class="ui mini button ss-pd-dnc-del" data-phone="'+d.phone+'">Удалить</button></td></tr>';
    }).join('');
    $('#ss-pd-dnc-table tbody').html(dncRows || '<tr><td colspan="4" class="ss-pd-muted">Пусто</td></tr>');
    if (typeof s.worker_log === 'string') $('#ss-pd-log').text(s.worker_log);
  }
  function refresh() {
    $.getJSON(base + 'status', function (res) {
      if (res && res.data) paint(res.data);
    });
  }

  function boot() {
    $('body').addClass('ss-pd-route');
    $('#page-header').hide();
    $('#ss-pd-queue').dropdown();

    $('#ss-pd-cfg').on('submit', function (e) {
      e.preventDefault();
      var $btn = $('#ss-pd-save');
      post('saveConfig', {
        queue: $('#ss-pd-queue').dropdown('get value') || $('#ss-pd-queue').val(),
        max_concurrent: $('#ss-pd-max').val(),
        caller_id: $('#ss-pd-cid').val(),
        caller_name: $('#ss-pd-cname').val(),
        ring_timeout_ms: $('#ss-pd-ring').val(),
        max_attempts: $('#ss-pd-attempts').val(),
        retry_delay_minutes: $('#ss-pd-retry').val(),
        dial_ratio: $('#ss-pd-ratio').val(),
        amd_enabled: $('#ss-pd-amd').is(':checked') ? '1' : '0',
        lab_mode: $('#ss-pd-lab').is(':checked') ? '1' : '0',
        campaign_paused: $('#ss-pd-pause').is(':checked') ? '1' : '0'
      }, $btn).done(function (res) {
        if (res && res.success) toastOk(res.message || 'Сохранено');
        else toastErr((res && res.message) || 'Ошибка');
      }).fail(function () { toastErr('Ошибка запроса'); });
    });

    $('#ss-pd-add').on('click', function () {
      var $btn = $(this);
      post('add', { phones: $('#ss-pd-phones').val() }, $btn).done(function (res) {
        if (res && res.success) { toastOk(res.message); $('#ss-pd-phones').val(''); refresh(); }
        else toastErr((res && res.message) || 'Ошибка');
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-import').on('click', function () {
      var $btn = $(this);
      var file = document.getElementById('ss-pd-csv').files[0];
      if (!file) { toastErr('Выберите CSV-файл'); return; }
      var fd = new FormData();
      fd.append('action', 'importCsv');
      fd.append('file', file);
      $btn.addClass('loading disabled');
      $.ajax({
        url: base + 'importCsv',
        method: 'POST',
        data: fd,
        processData: false,
        contentType: false,
        dataType: 'json'
      }).done(function (res) {
        if (res && res.success) {
          toastOk(res.message);
          if (res.data && res.data.status) paint(res.data.status); else refresh();
          $('#ss-pd-csv').val('');
        } else toastErr((res && res.message) || 'Ошибка');
      }).fail(function () { toastErr('Ошибка запроса'); })
        .always(function () { $btn.removeClass('loading disabled'); });
    });
    $('#ss-pd-lab-setup').on('click', function () {
      var $btn = $(this);
      post('labSetup', {}, $btn).done(function (res) {
        if (res && res.success) { toastOk(res.message); if (res.data && res.data.status) paint(res.data.status); else refresh(); }
        else toastErr((res && res.message) || 'Ошибка');
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-lab-demo').on('click', function () {
      var $btn = $(this);
      post('labDemo', {}, $btn).done(function (res) {
        if (res && res.success) { toastOk(res.message); if (res.data && res.data.status) paint(res.data.status); else refresh(); }
        else toastErr((res && res.message) || 'Ошибка');
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-start').on('click', function () {
      post('workerStart', { lab: '0' }, $(this)).done(function (res) {
        if (res && res.success) toastOk(res.message); else toastErr((res && res.message) || 'Ошибка');
        refresh();
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-start-lab').on('click', function () {
      post('workerStart', { lab: '1' }, $(this)).done(function (res) {
        if (res && res.success) toastOk(res.message); else toastErr((res && res.message) || 'Ошибка');
        refresh();
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-stop').on('click', function () {
      post('workerStop', {}, $(this)).done(function (res) {
        if (res && res.success) toastOk(res.message); else toastErr((res && res.message) || 'Ошибка');
        refresh();
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-reset').on('click', function () {
      post('resetStuck', {}, $(this)).done(function (res) {
        if (res && res.success) { toastOk(res.message); if (res.data && res.data.status) paint(res.data.status); }
        else toastErr((res && res.message) || 'Ошибка');
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-requeue').on('click', function () {
      post('requeue', {}, $(this)).done(function (res) {
        if (res && res.success) { toastOk(res.message); if (res.data && res.data.status) paint(res.data.status); }
        else toastErr((res && res.message) || 'Ошибка');
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-clear').on('click', function () {
      if (!confirm('Удалить завершённые и неудачные лиды из списка?')) return;
      post('clearCompleted', {}, $(this)).done(function (res) {
        if (res && res.success) { toastOk(res.message); if (res.data && res.data.status) paint(res.data.status); }
        else toastErr((res && res.message) || 'Ошибка');
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-dnc-add').on('click', function () {
      post('addDnc', { phones: $('#ss-pd-dnc-phones').val(), reason: 'ручной' }, $(this)).done(function (res) {
        if (res && res.success) { toastOk(res.message); $('#ss-pd-dnc-phones').val(''); if (res.data && res.data.status) paint(res.data.status); else refresh(); }
        else toastErr((res && res.message) || 'Ошибка');
      }).fail(function () { toastErr('Ошибка запроса'); });
    });
    $('#ss-pd-dnc-import').on('click', function () {
      var $btn = $(this);
      var file = document.getElementById('ss-pd-dnc-csv').files[0];
      if (!file) { toastErr('Выберите CSV'); return; }
      var fd = new FormData();
      fd.append('file', file);
      $btn.addClass('loading disabled');
      $.ajax({ url: base + 'importDnc', method: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
        .done(function (res) {
          if (res && res.success) { toastOk(res.message); if (res.data && res.data.status) paint(res.data.status); else refresh(); $('#ss-pd-dnc-csv').val(''); }
          else toastErr((res && res.message) || 'Ошибка');
        }).fail(function () { toastErr('Ошибка запроса'); })
        .always(function () { $btn.removeClass('loading disabled'); });
    });
    $(document).on('click', '.ss-pd-dnc-del', function () {
      var phone = $(this).data('phone');
      post('removeDnc', { phone: phone }, $(this)).done(function (res) {
        if (res && res.success) { toastOk(res.message); if (res.data && res.data.status) paint(res.data.status); else refresh(); }
        else toastErr((res && res.message) || 'Ошибка');
      });
    });
    $('#ss-pd-refresh').on('click', refresh);
    setInterval(refresh, 4000);
  }
  if (window.jQuery) $(boot); else document.addEventListener('DOMContentLoaded', boot);
})();
</script>
