<div class="ss-ac-page">
<script>$('body').addClass('ss-ac-route');</script>

    <div class="ss-ac-hero">
        <div class="ss-ac-hero-ico"><i class="phone volume icon"></i></div>
        <div class="ss-ac-hero-head">
            <h1>
                Активные вызовы
                <span class="ss-ac-ver">(Версия 1.0)</span>
                <i class="question circle outline icon ss-ac-help"
                   title="«Слушать» — вы слышите разговор, вас не слышно. «Подсказать» — менеджер слышит вас, клиент нет."></i>
            </h1>
            <p>Мониторинг текущих звонков</p>
        </div>
        <div class="ss-ac-asterisk" aria-hidden="true">
            <svg viewBox="0 0 64 64" width="34" height="34">
                <g fill="#f7941e">
                    <rect x="28" y="4" width="8" height="56" rx="4"/>
                    <rect x="28" y="4" width="8" height="56" rx="4" transform="rotate(45 32 32)"/>
                    <rect x="28" y="4" width="8" height="56" rx="4" transform="rotate(90 32 32)"/>
                    <rect x="28" y="4" width="8" height="56" rx="4" transform="rotate(135 32 32)"/>
                </g>
            </svg>
            <span>Asterisk</span>
        </div>
    </div>

    {% if extensions is empty %}
    <div class="ui warning message">
        Нет доступных SIP-абонентов. Добавьте сотрудника, чтобы использовать его телефон как телефон супервизора.
    </div>
    {% else %}
    <div class="ss-ac-chips">
        <span class="ss-ac-chip">
            <span class="ss-ac-chip-label">Сотрудник:</span> <b id="ss-ac-emp">—</b>
        </span>
        <span class="ss-ac-chip">
            <span class="ss-ac-chip-label">Внутренний номер:</span> <b id="ss-ac-ext">—</b>
        </span>
        <label class="ss-ac-chip ss-ac-chip-select">
            <span class="ss-ac-chip-label">Телефон супервизора:</span>
            <select id="ss-ac-supervisor">
                {% for number, name in extensions %}
                <option value="{{ number }}">{{ number }}{% if name %} — {{ name }}{% endif %}</option>
                {% endfor %}
            </select>
        </label>
        <span class="ss-ac-chip ss-ac-chip-user">
            <span class="ss-ac-chip-label">Пользователь:</span> {{ adminUser }}
        </span>
    </div>

    <div class="ss-ac-grid">
        <section class="ss-ac-panel ss-ac-panel-queue">
            <div class="ss-ac-panel-head">
                <i class="phone volume icon"></i>
                <select id="ss-ac-queue">
                    {% if queues is empty %}
                    <option value="">Нет очередей</option>
                    {% else %}
                    {% for queue in queues %}
                    <option value="{{ queue['id'] }}">{{ queue['label'] }}</option>
                    {% endfor %}
                    {% endif %}
                </select>
            </div>
            <div class="ss-ac-subtitle">Ожидают</div>
            <div class="ss-ac-waiting" id="ss-ac-waiting"></div>
        </section>

        <section class="ss-ac-panel ss-ac-panel-agents">
            <table class="ss-ac-agents">
                <thead>
                <tr>
                    <th>Агент</th>
                    <th>Собеседник</th>
                    <th></th>
                </tr>
                </thead>
                <tbody id="ss-ac-agents"></tbody>
            </table>
            <div class="ss-ac-legend">
                <span class="ss-ac-legend-item"><i class="ss-ac-dot dot-available"></i>Доступен</span>
                <span class="ss-ac-legend-item"><i class="ss-ac-dot dot-in_call"></i>В разговоре</span>
                <span class="ss-ac-legend-item"><i class="ss-ac-dot dot-ringing"></i>Дозвон</span>
                <span class="ss-ac-legend-item"><i class="ss-ac-dot dot-listening"></i>Подслушивает</span>
                <span class="ss-ac-legend-item"><i class="ss-ac-dot dot-offline"></i>Отключён</span>
            </div>
        </section>
    </div>

    <section class="ss-ac-panel ss-ac-panel-calls">
        <table class="ss-ac-calls">
            <thead>
            <tr>
                <th class="col-start">Начало</th>
                <th>Кто</th>
                <th>Кому</th>
                <th class="col-num">Ожидание</th>
                <th class="col-num">Разговор</th>
                <th class="col-actions">Действия</th>
            </tr>
            </thead>
            <tbody id="ss-ac-calls"></tbody>
        </table>
        <div class="ss-ac-empty" id="ss-ac-empty" hidden>
            <i class="phone slash icon"></i>
            <p>Активных вызовов нет</p>
        </div>
    </section>

    <div class="ss-ac-toast" id="ss-ac-toast" hidden></div>
    {% endif %}
</div>
