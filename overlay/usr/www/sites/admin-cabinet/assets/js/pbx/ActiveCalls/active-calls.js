/* global $ */
(function () {
  'use strict';

  var REFRESH_MS = 2500;
  var LS_KEY = 'ss-ac-supervisor';
  var STATUS_LABELS = {
    available: 'Доступен',
    in_call: 'В разговоре',
    ringing: 'Дозвон',
    listening: 'Подслушивает',
    offline: 'Отключён'
  };
  var SOFT_LABELS = {
    online: 'На линии',
    dial: 'Обзвон',
    busy: 'Занят'
  };

  var root = null;
  var state = { queue: '', supervisor: '', queueSig: '', last: null };
  var $supervisor, $queue, $emp, $ext, $waiting, $agents, $calls, $empty, $toast;
  var inFlight = false;
  var pendingReload = false;
  var timer = null;
  var lastToastText = '';
  var lastToastAt = 0;

  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function fmtDuration(seconds) {
    var total = Math.max(0, parseInt(seconds, 10) || 0);
    var m = Math.floor(total / 60);
    var s = total % 60;
    return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
  }

  function fmtClock(secondsAgo) {
    var d = new Date((Math.floor(Date.now() / 1000) - Math.max(0, parseInt(secondsAgo, 10) || 0)) * 1000);
    function p(n) { return (n < 10 ? '0' : '') + n; }
    return p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
  }

  function party(number, name) {
    if (!number) {
      return '—';
    }
    if (name) {
      return '<i class="user outline icon"></i>' + esc(name) + ' &lt;' + esc(number) + '&gt;';
    }
    return esc(number);
  }

  function showToast(text, ok) {
    var now = Date.now();
    // Do not re-show the same polling error every 2.5 s.
    if (!ok && text === lastToastText && now - lastToastAt < 10000) {
      return;
    }
    lastToastText = text;
    lastToastAt = now;
    $toast.text(text).removeAttr('hidden')
      .toggleClass('is-error', !ok)
      .toggleClass('is-ok', ok);
    window.clearTimeout(showToast.timerId);
    showToast.timerId = window.setTimeout(function () {
      $toast.attr('hidden', true);
    }, 6000);
  }

  function updateIdentity() {
    var $opt = $supervisor.find('option:selected');
    var text = $opt.text();
    var ext = $supervisor.val() || '';
    var parts = text.split('—');
    var name = parts.length > 1 ? parts.slice(1).join('—').trim() : '';
    $emp.text(name || '—');
    $ext.text(ext || '—');
    state.supervisor = ext;
  }

  function syncQueueOptions(queues, selected) {
    var signature = (queues || []).map(function (q) { return q.id + ':' + q.label; }).join('|');
    if (signature === state.queueSig) {
      return;
    }
    state.queueSig = signature;
    var html = (queues || []).map(function (q) {
      return '<option value="' + esc(q.id) + '">' + esc(q.label) + '</option>';
    }).join('');
    if (html) {
      $queue.html(html);
    }
    if (selected) {
      $queue.val(selected);
      state.queue = selected;
    }
  }

  function renderWaiting(items) {
    if (!items || !items.length) {
      $waiting.html('<div class="ss-ac-muted">Нет ожидающих</div>');
      return;
    }
    $waiting.html(items.map(function (item) {
      return '<div class="ss-ac-wait-item">'
        + '<i class="phone icon"></i>'
        + '<div>'
        + '<div class="ss-ac-wait-caller">' + (item.caller ? esc(item.caller) : '—') + '</div>'
        + '<div class="ss-ac-wait-time">ожидание: ' + (parseInt(item.wait, 10) || 0) + '</div>'
        + '</div>'
        + '</div>';
    }).join(''));
  }

  function renderAgents(agents) {
    if (!agents || !agents.length) {
      $agents.html('<tr><td colspan="3" class="ss-ac-muted">Нет агентов в очереди</td></tr>');
      return;
    }

    $agents.html(agents.map(function (agent) {
      var isSelf = String(agent.ext) === String(state.supervisor);
      var soft = agent.soft && SOFT_LABELS[agent.soft] ? agent.soft : '';
      var rowClass = 'ss-ac-agent-row is-' + esc(agent.status) + (soft ? ' is-soft-' + esc(soft) : '');
      var selfBadge = isSelf ? '<span class="ss-ac-self-badge">Вы</span>' : '';
      var softBadge = soft ? '<span class="ss-ac-soft is-' + esc(soft) + '">' + esc(SOFT_LABELS[soft]) + '</span>' : '';
      var stateText = STATUS_LABELS[agent.status] || '';
      if (soft === 'busy') {
        stateText = SOFT_LABELS.busy;
      } else if (soft === 'dial' && agent.status === 'available') {
        stateText = SOFT_LABELS.dial;
      } else if (soft === 'online' && agent.status === 'offline') {
        stateText = SOFT_LABELS.online;
      }
      var spy = '';
      if (agent.status === 'in_call' && agent.channel) {
        spy = '<button type="button" class="ss-ac-icon-btn ss-ac-agent-spy"'
          + ' data-channel="' + esc(agent.channel) + '" data-mode="listen"'
          + ' title="Слушать разговор" aria-label="Слушать разговор"><i class="eye icon"></i></button>';
      }
      return '<tr class="' + rowClass + '" data-agent="' + esc(agent.ext) + '">'
        + '<td class="ss-ac-agent-cell">'
        + '<span class="ss-ac-ext-chip">' + esc(agent.ext) + '</span>'
        + '<span class="ss-ac-agent-meta">'
        + '<span class="ss-ac-agent-name">' + (agent.name ? esc(agent.name) : '—') + selfBadge + softBadge + '</span>'
        + '<span class="ss-ac-agent-status">' + esc(stateText) + '</span>'
        + '</span>'
        + '</td>'
        + '<td class="ss-ac-peer">' + (agent.peer ? esc(agent.peer) : '-') + '</td>'
        + '<td class="ss-ac-agent-action">' + spy + '</td>'
        + '</tr>';
    }).join(''));
  }

  function renderCalls(calls, waiting, queueLabel) {
    var rows = [];

    (calls || []).forEach(function (call) {
      var isSelf = String(call.agentExt) === String(state.supervisor);
      var isDialing = call.state === 'dialing';
      rows.push({
        ago: parseInt(call.duration, 10) || 0,
        agent: call.agentExt || '',
        cls: 'ss-ac-call-row ' + (isDialing ? 'is-dialing' : 'is-busy') + (isSelf ? ' is-self' : ''),
        who: party(call.caller, call.callerName),
        whom: party(call.callee, call.calleeName),
        wait: '—',
        talk: isDialing ? '—' : fmtDuration(call.duration),
        actions: '<button type="button" class="ss-ac-icon-btn ss-ac-call-btn"'
          + ' data-channel="' + esc(call.channel) + '" data-mode="listen"'
          + ' title="Слушать" aria-label="Слушать"><i class="eye icon"></i></button>'
          + '<button type="button" class="ss-ac-icon-btn is-whisper ss-ac-call-btn"'
          + ' data-channel="' + esc(call.channel) + '" data-mode="whisper"'
          + ' title="Подсказать менеджеру" aria-label="Подсказать менеджеру"><i class="comment outline icon"></i></button>'
      });
    });

    (waiting || []).forEach(function (item) {
      rows.push({
        ago: parseInt(item.wait, 10) || 0,
        agent: '',
        cls: 'ss-ac-call-row is-waiting',
        who: item.caller ? esc(item.caller) : '—',
        whom: esc(queueLabel || '—'),
        wait: String(parseInt(item.wait, 10) || 0),
        talk: '—',
        actions: ''
      });
    });

    rows.sort(function (a, b) { return b.ago - a.ago; });

    if (!rows.length) {
      $calls.html('');
      $empty.removeAttr('hidden');
      return;
    }

    $empty.attr('hidden', true);
    $calls.html(rows.map(function (row) {
      return '<tr class="' + row.cls + '" data-agent="' + esc(row.agent) + '">'
        + '<td class="col-start">' + fmtClock(row.ago) + '</td>'
        + '<td>' + row.who + '</td>'
        + '<td>' + row.whom + '</td>'
        + '<td class="col-num">' + row.wait + '</td>'
        + '<td class="col-num">' + row.talk + '</td>'
        + '<td class="col-actions">' + row.actions + '</td>'
        + '</tr>';
    }).join(''));
  }

  function render(data) {
    state.last = data;
    syncQueueOptions(data.queues || [], data.queue || state.queue);
    renderWaiting(data.waiting || []);
    renderAgents(data.agents || []);
    renderCalls(data.calls || [], data.waiting || [], data.queueLabel || '');
  }

  function load() {
    if (document.hidden) {
      return;
    }
    if (inFlight) {
      // A poll started with the previous queue is still running: repeat the
      // request right after it finishes instead of dropping the user action.
      pendingReload = true;
      return;
    }
    inFlight = true;
    var queue = state.queue || $queue.val() || '';
    $.getJSON(root + 'list', { queue: queue })
      .done(function (res) {
        if (!res || res.success === false) {
          showToast((res && res.message) || 'AMI недоступен', false);
          return;
        }
        var data = res.data || {};
        // Ignore a delayed answer for the queue that is no longer selected,
        // otherwise the dropdown jumps back to the previous department.
        if (data.queue && state.queue && data.queue !== state.queue) {
          pendingReload = true;
          return;
        }
        render(data);
      })
      .fail(function () {
        showToast('Сервер недоступен', false);
      })
      .always(function () {
        inFlight = false;
        if (pendingReload) {
          pendingReload = false;
          load();
        }
      });
  }

  function sendSpy(channel, mode, $button) {
    var supervisor = $supervisor.val();
    if (!supervisor) {
      showToast('Выберите свой телефон', false);
      return;
    }
    var agent = $button.closest('tr').data('agent');
    if (agent && String(agent) === String(supervisor)) {
      showToast('Это ваш собственный вызов', false);
      return;
    }

    $button.addClass('loading disabled');
    $.ajax({
      url: root + 'spy',
      method: 'POST',
      dataType: 'json',
      data: { supervisor: supervisor, channel: channel, mode: mode }
    })
      .done(function (res) {
        if (!res || !res.success) {
          showToast((res && res.message) || 'Не удалось подключиться', false);
          return;
        }
        showToast(res.message || 'Звоним на ваш телефон', true);
      })
      .fail(function () {
        showToast('Сервер недоступен', false);
      })
      .always(function () {
        $button.removeClass('loading disabled');
      });
  }

  function boot() {
    $supervisor = $('#ss-ac-supervisor');
    if (!$supervisor.length) {
      return;
    }

    root = (window.globalRootUrl || '/admin-cabinet/') + 'active-calls/';
    $queue = $('#ss-ac-queue');
    $emp = $('#ss-ac-emp');
    $ext = $('#ss-ac-ext');
    $waiting = $('#ss-ac-waiting');
    $agents = $('#ss-ac-agents');
    $calls = $('#ss-ac-calls');
    $empty = $('#ss-ac-empty');
    $toast = $('#ss-ac-toast');

    var saved = window.localStorage ? window.localStorage.getItem(LS_KEY) : null;
    if (saved && $supervisor.find('option[value="' + saved + '"]').length) {
      $supervisor.val(saved);
    }
    state.supervisor = $supervisor.val() || '';
    state.queue = $queue.val() || '';
    updateIdentity();

    $supervisor.on('change', function () {
      if (window.localStorage) {
        window.localStorage.setItem(LS_KEY, $supervisor.val());
      }
      updateIdentity();
      if (state.last) {
        renderAgents(state.last.agents || []);
        renderCalls(state.last.calls || [], state.last.waiting || [], state.last.queueLabel || '');
      }
    });

    $queue.on('change', function () {
      state.queue = $queue.val();
      load();
    });

    $(document).on('click', '.ss-ac-call-btn, .ss-ac-agent-spy', function () {
      var $btn = $(this);
      if ($btn.hasClass('loading') || $btn.hasClass('disabled')) {
        return;
      }
      sendSpy($btn.data('channel'), $btn.data('mode'), $btn);
    });

    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) {
        load();
      }
    });

    load();
    timer = window.setInterval(load, REFRESH_MS);
    window.addEventListener('beforeunload', function () {
      window.clearInterval(timer);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
}());
