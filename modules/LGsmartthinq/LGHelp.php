<?php

if (!function_exists('lg_smartthinq_text')) {
    include_once __DIR__ . '/LGsmartthinq_text.inc.php';
}

/**
 * Описание работы устройства по конфигурации модели (LGAPI_configuration_<deviceType>.json).
 * Всё, что зависит от модели (команды, курсы, параметры, поля опроса), строится из JSON,
 * а не пишется в шаблон руками. Выдаёт готовый HTML, весь вывод экранируется.
 * Намеренно без синтаксиса новее PHP 7.0 (на Raspberry стоит 7.3).
 */
class LGHelp
{
    private static function t($key, $default = '')
    {
        return lg_smartthinq_text('LGSMARTHINQ_' . $key, $default);
    }

    private static function current_language()
    {
        $lang = defined('SETTINGS_SITE_LANGUAGE') ? strtolower((string)SETTINGS_SITE_LANGUAGE) : 'en';
        return $lang === 'ua' ? 'uk' : $lang;
    }

    # действие из ControlWifi.action => публичный метод модуля LGsmartthinq
    private static $ACTION_METHODS = array(
        'OperationStart' => 'start_wash',
        'OperationStop' => 'stop_wash',
        'OperationWakeUp' => 'wake_up_device',
        'PowerOff' => 'power_off_device',
    );

    const TOKEN = '@@DEVICE_ID@@'; # на его место при выдаче подставляется id устройства (HTML собирается один раз на тип)
    public static $builds = 0;     # сколько раз HTML реально собирался (для тестов и отладки)
    private static $ru = null;     # встроенный русский словарь (LGHelp_ru.json)
    private static $pack = array(); # сохранённый модулем языковой пакет LG: ключ => текст
    private static $pack_lang = '';

    private static function ru()
    {
        if (self::$ru === null) {
            $data = is_readable(__DIR__ . '/LGHelp_ru.json') ? json_decode(file_get_contents(__DIR__ . '/LGHelp_ru.json'), true) : null;
            self::$ru = is_array($data) ? $data : array();
        }
        return self::$ru;
    }

    private static function load_pack($type)
    {
        self::$pack = array();
        self::$pack_lang = '';
        $file = __DIR__ . '/LGAPI_localization_' . $type . '.json';
        if (is_readable($file)) {
            $data = json_decode(file_get_contents($file), true);
            if (is_array($data) && isset($data['pack']) && is_array($data['pack'])) {
                self::$pack = $data['pack'];
                self::$pack_lang = (string)($data['_language'] ?? '');
            }
        }
    }

    static function esc($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    # В пакетах LG встречаются русские слова с латинскими буквами-двойниками ("Tиxая", "Блoкиpoвкa"): в слове,
    # где есть кириллица, латинские A B C E H K M O P T X Y a c e o p x y заменяются кириллическими.
    static function fix_homoglyphs($text)
    {
        $map = array('A' => 'А', 'B' => 'В', 'C' => 'С', 'E' => 'Е', 'H' => 'Н', 'K' => 'К', 'M' => 'М', 'O' => 'О',
            'P' => 'Р', 'T' => 'Т', 'X' => 'Х', 'Y' => 'У', 'a' => 'а', 'c' => 'с', 'e' => 'е', 'o' => 'о',
            'p' => 'р', 'x' => 'х', 'y' => 'у');
        return preg_replace_callback('/\S+/u', function ($m) use ($map) {
            return preg_match('/\p{Cyrillic}/u', $m[0]) ? strtr($m[0], $map) : $m[0];
        }, (string)$text);
    }

    # Короткая подпись из данных LG: латинские двойники букв исправлены, лишняя точка в конце одиночной фразы убрана
    # ("Пятна пота." -> "Пятна пота")
    static function tidy_label($text)
    {
        $text = self::fix_homoglyphs(trim((string)$text)); # длина считается без mbstring (его может не быть)
        if (substr_count($text, '.') === 1 && substr($text, -1) === '.' && preg_match_all('/./us', $text) <= 40) {
            $text = rtrim($text, '.');
        }
        return $text;
    }

    # Описание курса (ключ *_SCRIPT_S): сохранённый пакет LG, затем официальный текст из словаря; иначе ''
    static function script_text($key)
    {
        $key = (string)$key;
        if ($key === '') {
            return '';
        }
        $text = self::fix_homoglyphs(trim((string)(self::$pack[$key] ?? '')));
        if ($text !== '') {
            return $text;
        }
        $ru = self::ru();
        return (string)($ru['keys'][$key] ?? '');
    }

    # Подпись для ключа вида @WM_TITAN2_OPTION_SPIN_800_W: русский текст из сохранённого пакета LG, затем встроенный
    # русский словарь, затем любой текст пакета, затем расшифровка самого ключа ("Spin 800"). Ключ остаётся в title.
    static function label($key)
    {
        $key = (string)$key;
        if ($key === '' || $key[0] !== '@') {
            return $key;
        }
        $ru = self::ru();
        if (in_array($key, (array)($ru['overrides'] ?? array()), true) && !empty($ru['keys'][$key])) {
            return $ru['keys'][$key]; # свой текст важнее текста LG (например, статус вместо команды)
        }
        $official = self::tidy_label((string)(self::$pack[$key] ?? ''));
        if ($official !== '' && preg_match('/\p{Cyrillic}/u', $official)) {
            return $official;
        }
        if (isset($ru['keys'][$key]) && $ru['keys'][$key] !== '') {
            return $ru['keys'][$key];
        }
        if ($official !== '') {
            return $official;
        }
        $s = substr($key, 1);
        if (preg_match('/^CP_(\w+?)_EN_W$/', $s, $m)) {
            return ucfirst(strtolower($m[1]));
        }
        $s = preg_replace('/_W$/', '', $s);
        $s = preg_replace('/^.*?(?:SMARTCOURSE|COURSE|OPTION)_/', '', $s);
        return ucwords(strtolower(str_replace('_', ' ', $s)));
    }

    # Официальная русская подпись LG для ключа (из сохранённого пакета или из списка lg_keys словаря), иначе ''
    static function lg_label($key)
    {
        $key = (string)$key;
        $ru = self::ru();
        if (in_array($key, (array)($ru['overrides'] ?? array()), true)) {
            return '';
        }
        $official = self::tidy_label((string)(self::$pack[$key] ?? ''));
        if ($official !== '' && preg_match('/\p{Cyrillic}/u', $official)) {
            return $official;
        }
        return in_array($key, (array)($ru['lg_keys'] ?? array()), true) ? (string)($ru['keys'][$key] ?? '') : '';
    }

    # Русское название параметра/флага/поля опроса (Wash, ChildLock, State...), иначе $fallback
    static function param_label($name, $fallback = '')
    {
        $ru = self::ru();
        return isset($ru['params'][$name]) ? $ru['params'][$name] : $fallback;
    }

    static function camel_label($name)
    {
        return preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', (string)$name);
    }

    static function load($type, &$source)
    {
        $files = array(
            'modules/LGsmartthinq/docs/LGAPI_configuration_' . $type . '.json' => __DIR__ . '/docs/LGAPI_configuration_' . $type . '.json',
            'modules/LGsmartthinq/LGAPI_configuration_' . $type . '.json' => __DIR__ . '/LGAPI_configuration_' . $type . '.json',
        );
        foreach ($files as $title => $file) {
            if (!is_readable($file)) {
                continue;
            }
            $raw = preg_replace('/^\x{feff}/u', '', file_get_contents($file));
            $config = json_decode($raw, true);
            if (is_array($config)) {
                $source = $title;
                return $config;
            }
        }
        return null;
    }

    private static function valid_type($type)
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]+$/', (string)$type);
    }

    # Предупреждение вместо справки: тип неизвестен или нет конфигурации модели
    private static function alert($type)
    {
        if (!self::valid_type($type)) {
            return self::t('HELP_ALERT_UNKNOWN_TYPE', '<div class="alert alert-warning">The device type (<code>deviceType</code>) is not known yet: it is written to the <code>Data</code> tab after the first poll by the module daemon <code>scripts/cycle_LGsmartthinq.php</code>.</div>');
        }
        return sprintf(self::t('HELP_ALERT_NO_CONFIG', '<div class="alert alert-warning">For device type <code>%s</code> there is no valid <code>LGAPI_configuration_%s.json</code> file in <code>modules/LGsmartthinq/docs/</code> or <code>modules/LGsmartthinq/</code> (the module downloads it into the second directory after the first request to the device).</div>'), self::esc($type), self::esc($type));
    }

    # Тяжёлая часть: разбор конфигурации и пакета локализации, сборка HTML. Возвращает array(body, options, smart) или null.
    private static function build($type)
    {
        $source = '';
        $config = self::load($type, $source);
        if ($config === null) {
            return null;
        }
        self::$builds++;
        self::load_pack($type);
        return array(
            'body' => self::section_info($config, $type, $source)
                . self::section_config($config)
                . self::section_commands($config)
                . self::section_courses($config)
                . self::section_params($config)
                . self::section_examples($config, self::TOKEN)
                . self::section_monitoring($config),
            'options' => self::options_html($config),
            'smart' => !empty($config['SmartMode']),
            '_lang' => self::current_language(),
        );
    }

    # Без кеша (как раньше): собирается при каждом вызове
    static function render($device_id, $type)
    {
        $type = (string)$type;
        $data = self::valid_type($type) ? self::build($type) : null;
        if ($data === null) {
            return self::alert($type);
        }
        return str_replace(self::TOKEN, (string)(int)$device_id, $data['body']);
    }

    static function cache_file($type)
    {
        return __DIR__ . '/LGAPI_help_' . $type . '.json';
    }

    # Путь к конфигурации модели, из которой строится справка (docs/ рядом с модулем приоритетнее), или null
    static function config_path($type)
    {
        foreach (array(__DIR__ . '/docs/LGAPI_configuration_' . $type . '.json',
                     __DIR__ . '/LGAPI_configuration_' . $type . '.json') as $file) {
            if (is_readable($file)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Готовая справка для типа устройства из файла-кеша LGAPI_help_<тип>.json: при выдаче читается только он, конфигурация
     * и пакет локализации не разбираются. Кеш пересобирается, если какой-то из исходников (конфигурация, пакет
     * локализации, словарь, этот файл) новее него. null - нет конфигурации для этого типа.
     */
    static function cached($type)
    {
        $type = (string)$type;
        if (!self::valid_type($type) || ($config_path = self::config_path($type)) === null) {
            return null;
        }
        $file = self::cache_file($type);
        $newest = 0;
        foreach (array($config_path, __DIR__ . '/LGAPI_localization_' . $type . '.json', __DIR__ . '/LGHelp_ru.json', __FILE__) as $source) {
            clearstatcache(true, $source);
            if (is_readable($source)) {
                $newest = max($newest, filemtime($source));
            }
        }
        clearstatcache(true, $file);
        if (is_readable($file) && filemtime($file) >= $newest) {
            $data = json_decode(file_get_contents($file), true);
            if (is_array($data) && isset($data['body'], $data['options'], $data['smart'], $data['_lang'])
                && $data['_lang'] === self::current_language()) {
                return $data;
            }
        }
        $data = self::build($type);
        if ($data !== null) {
            $tmp = $file . '.tmp' . getmypid();
            if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE)) !== false) { # нет прав на запись - справка просто не кешируется
                @rename($tmp, $file);
            }
            @unlink($tmp);
        }
        return $data;
    }

    # Для демона опроса: заранее собрать кеш справки (на Raspberry сборка тяжёлая, на странице её быть не должно)
    static function ensure_cache($type)
    {
        return self::cached($type) !== null;
    }

    static function render_cached($device_id, $type)
    {
        $data = self::cached($type);
        return $data === null ? self::alert((string)$type) : str_replace(self::TOKEN, (string)(int)$device_id, $data['body']);
    }

    /**
     * Вся вкладка "Описание работы" готовой строкой, без шаблонизатора Majordomo: заголовок, вкладки карточки и
     * справка. Общая часть берётся из templates/LGsmartthinq/lgsmarthinq_devices_help.html простой подстановкой.
     * null - шаблон не найден (тогда вкладку покажет обычный путь через шаблонизатор).
     */
    static function page($device_id, $title, $type, $data_source = 'lgsmarthinq_devices')
    {
        $device_id = (int)$device_id;
        $template = @file_get_contents(dirname(dirname(__DIR__)) . '/templates/LGsmartthinq/lgsmarthinq_devices_help.html');
        if ($template === false) {
            return null;
        }
        $general = self::esc(self::t('TAB_GENERAL', 'General'));
        $data_label = self::esc(self::t('TAB_DATA', 'Data'));
        $help_label = self::esc(self::t('TAB_HELP', 'How it works'));
        $template = preg_replace_callback('/<#LANG_([A-Z0-9_]+)#>/', function ($m) {
            return lg_smartthinq_text($m[1], $m[0]);
        }, $template);
        $data = self::cached($type);
        $body = $data === null ? self::alert((string)$type) : str_replace(self::TOKEN, (string)$device_id, $data['body']);
        $intro = str_replace(
            array('<#ID#>', '[#HELP_HTML#]'),
            array((string)$device_id, $body),
            $template
        );
        $href = '?data_source=' . rawurlencode($data_source) . '&view_mode=edit_lgsmarthinq_devices&id=' . $device_id . '&tab=';
        $nav = '<ul class="nav nav-tabs"><li><a href="' . self::esc($href) . '">' . $general . '</a></li>'
            . '<li><a href="' . self::esc($href) . 'data">' . $data_label . '</a></li>'
            . '<li class="active"><a href="' . self::esc($href) . 'help">' . $help_label . '</a></li></ul>';
        return ((string)$title !== '' ? '<h4>' . self::esc($title) . '</h4>' : '') . $nav . '&nbsp;<br/>' . $intro;
    }

    # действие ControlWifi.action => режим из SmartMode, который его запускает (start_smart_mode)
    private static function smart_actions($config)
    {
        $result = array();
        foreach (($config['SmartMode'] ?? array()) as $mode => $def) {
            foreach (($def['control'] ?? array()) as $control) {
                if (isset($control['command'])) {
                    $result[$control['command']] = $mode;
                }
            }
        }
        return $result;
    }

    private static function start_template($config)
    {
        return $config['ControlWifi']['action']['OperationStart']['data'] ?? null;
    }

    private static function slots($template)
    {
        preg_match_all('/\{\{(\w+)\}\}/', (string)$template, $m);
        return array_values(array_unique($m[1]));
    }

    private static function sorted($items)
    {
        uksort($items, function ($a, $b) {
            return (int)$a - (int)$b;
        });
        return $items;
    }

    private static function section_info($config, $type, $source)
    {
        $html = sprintf(self::t('HELP_DEVICE_TYPE', '<h4>Device: type %s</h4>'), self::esc($type));
        $info = $config['Info'] ?? array();
        if ($info) {
            $parts = array();
            foreach ($info as $k => $v) {
                if (is_scalar($v)) {
                    $parts[] = '<b>' . self::esc($k) . ':</b> ' . self::esc($v);
                }
            }
            $html .= '<p>' . implode(' &nbsp;|&nbsp; ', $parts) . '</p>';
        }
        $labels = self::$pack
            ? sprintf(self::t('HELP_INFO_PACK', 'LG language pack (<code>LGAPI_localization_%s.json</code>%s) and the built-in Russian dictionary for keys where the pack has no Russian text'),
                self::esc($type), (self::$pack_lang !== '' ? sprintf(self::t('HELP_INFO_PACK_LANG', ', language %s'), self::esc(self::$pack_lang)) : ''))
            : self::t('HELP_INFO_BUILTIN', 'the built-in Russian dictionary (the LG language pack is not saved yet — the module downloads it while polling the device with the daemon)');
        $html .= sprintf(self::t('HELP_INFO_FROM', '<p class="help-block">Everything below is built from <code>%s</code>. Labels: %s; the dictionary translation is by meaning, not official. The original LG key is visible in the tooltip.</p>'),
            self::esc($source), $labels);
        return $html;
    }

    private static function section_config($config)
    {
        $cfg = $config['Config'] ?? array();
        $parts = array();
        $names = array(
            'defaultCourseId' => self::t('HELP_CONFIG_DEFAULT_COURSE', 'default course'),
            'defaultSmartCourseId' => self::t('HELP_CONFIG_DEFAULT_SMART', 'default smart course'),
            'tubCleanCourseId' => self::t('HELP_CONFIG_TUB_CLEAN', 'drum clean course'),
            'maxDownloadCourseNum' => self::t('HELP_CONFIG_MAX_SMART', 'smart courses stored in the washer at once'),
        );
        foreach ($names as $key => $title) {
            if (isset($cfg[$key])) {
                $parts[] = $title . ': <b>' . self::esc($cfg[$key]) . '</b>';
            }
        }
        if (isset($cfg['standbyEnable'])) {
            $parts[] = sprintf(self::t('HELP_CONFIG_STANDBY', 'standby mode (WakeUp needed before a command): <b>%s</b>'),
                $cfg['standbyEnable'] ? self::t('HELP_YES', 'yes') : self::t('HELP_NO', 'no'));
        }
        return $parts ? '<p>' . implode(' &nbsp;|&nbsp; ', $parts) . '</p>' : '';
    }

    private static function section_commands($config)
    {
        $html = self::t('HELP_COMMANDS_TITLE', '<h4>Commands supported by this device</h4>');
        $actions = $config['ControlWifi']['action'] ?? array();
        if (!$actions) {
            return $html . self::t('HELP_COMMANDS_NO_ACTION', '<p>No <code>ControlWifi.action</code> in the config — control of this device type via the module is not described.</p>');
        }
        $html .= '<table class="table table-striped"><tr><th>' . self::esc(self::t('HELP_TH_ACTION', 'Action')) . '</th><th>'
            . self::esc(self::t('HELP_TH_CMD', 'cmd / cmdOpt / value')) . '</th><th>'
            . self::esc(self::t('HELP_TH_METHOD', 'Module method')) . '</th><th>'
            . self::esc(self::t('HELP_TH_DATA', 'With data')) . '</th></tr>';
        $smart = self::smart_actions($config);
        foreach ($actions as $name => $action) {
            $method = self::$ACTION_METHODS[$name] ?? null;
            if (!$method && isset($smart[$name])) {
                $method = sprintf(self::t('HELP_METHOD_SMART', 'start_smart_mode (mode %s)'), $smart[$name]);
            }
            if ($name == 'OperationStop') {
                $method = self::t('HELP_METHOD_STOP', 'stop_wash = pause_wash (pause)');
            }
            if ($name == 'OperationStart') {
                $method = self::t('HELP_METHOD_START', 'start_wash; resume_wash (resume from PAUSE)');
            }
            $call = array_filter(array($action['cmd'] ?? '', $action['cmdOpt'] ?? '', $action['value'] ?? ''), 'strlen');
            $html .= '<tr><td><code>' . self::esc($name) . '</code></td><td>'
                . ($call ? self::esc(implode(' / ', $call)) : '—')
                . '</td><td>' . ($method ? '<code>' . self::esc($method) . '</code>' : self::esc(self::t('HELP_METHOD_NONE', 'no (not called by the module directly)')))
                . '</td><td>' . (isset($action['data']) ? self::esc(self::t('HELP_YES_DATA', 'yes')) : self::esc(self::t('HELP_NO_DATA', 'no'))) . '</td></tr>';
        }
        $html .= '</table>';
        $has_pause = false;
        foreach (array_keys($actions) as $name) {
            if (preg_match('/pause|resume/i', $name)) {
                $has_pause = true;
            }
        }
        if (!$has_pause) {
            $stop = isset($actions['OperationStop']);
            $html .= self::t('HELP_NO_PAUSE_INTRO', '<p class="help-block">There are no separate &laquo;pause&raquo;/&laquo;resume&raquo; actions in <code>ControlWifi.action</code> for this model. ')
                . ($stop ? self::t('HELP_NO_PAUSE_STOP', 'According to the LG app code, the &laquo;Pause&raquo; button sends the same <code>OperationStop</code> (in the module this is <code>stop_wash</code> / the <code>Stop</code> command): the washer enters the <code>PAUSE</code> state. Resume in the app is Start in the <code>PAUSE</code> state with the current course parameters and <code>InitialBit=0</code>: this is <code>resume_wash</code> (parameters are taken from what the washer reports in monitoring; it works only from <code>PAUSE</code>, not verified on a real washer). By default <code>start_wash</code> sends <code>InitialBit=1</code>, which starts a new cycle.') : '') . '</p>';
        }
        return $html;
    }

    private static function course_option($id, $course, $with_hint, $selected = false)
    {
        $hint = '';
        if ($with_hint) {
            $defaults = array();
            foreach (($course['function'] ?? array()) as $f) {
                $defaults[] = ($f['value'] ?? '?') . '=' . ($f['default'] ?? '');
            }
            $hint = (string)($course['name'] ?? '');
            $script = self::script_text($course['script'] ?? '');
            if ($script !== '') {
                $hint .= ' — ' . $script;
            }
            if (isset($course['Course'])) {
                $hint .= sprintf(self::t('HELP_HINT_BASE_COURSE', '; base Course=%s'), $course['Course']);
            }
            if ($defaults) {
                $hint .= sprintf(self::t('HELP_HINT_DEFAULTS', '; defaults: %s'), implode(', ', $defaults));
            }
        }
        return '<option value="' . self::esc($id) . '"' . ($selected ? ' selected' : '')
            . ($hint !== '' ? ' title="' . self::esc($hint) . '"' : '') . '>'
            . self::esc($id) . ' — ' . self::esc(self::label($course['name'] ?? $id)) . '</option>';
    }

    # Умные курсы по категориям из Config.SmartCourseCategory (остальные - в группе "Прочие")
    private static function smart_groups($config)
    {
        $smart = self::sorted((array)($config['SmartCourse'] ?? array()));
        $groups = array();
        $used = array();
        foreach (($config['Config']['SmartCourseCategory'] ?? array()) as $category) {
            $ids = array();
            foreach (($category['courseIdList'] ?? array()) as $id) {
                if (isset($smart[$id])) {
                    $ids[] = $id;
                    $used[$id] = true;
                }
            }
            if ($ids) {
                $groups[self::label($category['label'] ?? '')] = $ids;
            }
        }
        $rest = array_values(array_diff(array_keys($smart), array_keys($used)));
        if ($rest) {
            $groups[$groups ? self::t('HELP_SMART_GROUP_OTHER', 'Other') : self::t('HELP_SMART_GROUP_ALL', 'Smart courses')] = $rest;
        }
        return array($smart, $groups);
    }

    static function has_smart_mode($type)
    {
        $data = self::cached($type);
        return $data !== null && $data['smart'];
    }

    # <optgroup>/<option> для выбора курса в карточке устройства; по умолчанию выбран Config.defaultCourseId
    static function course_options($type)
    {
        $data = self::cached($type);
        return $data === null ? '' : $data['options'];
    }

    private static function options_html($config)
    {
        $html = '';
        if (!empty($config['Course']) && is_array($config['Course'])) {
            $html .= '<optgroup label="' . self::esc(self::t('HELP_OPTGROUP_COURSES', 'Courses')) . '">';
            foreach (self::sorted($config['Course']) as $id => $course) {
                $html .= self::course_option($id, $course, false, (string)$id === (string)($config['Config']['defaultCourseId'] ?? ''));
            }
            $html .= '</optgroup>';
        }
        list($smart, $groups) = self::smart_groups($config);
        foreach ($groups as $label => $ids) {
            $html .= '<optgroup label="' . self::esc($label) . '">';
            foreach ($ids as $id) {
                $html .= self::course_option($id, $smart[$id], false);
            }
            $html .= '</optgroup>';
        }
        return $html;
    }

    private static function section_courses($config)
    {
        $html = '';
        if (!empty($config['Course']) && is_array($config['Course'])) {
            $items = self::sorted($config['Course']);
            $html .= '<div class="form-group"><label class="control-label">'
                . sprintf(self::t('HELP_COURSES_LABEL_COURSE', 'Course — courses (programs) (%d):'), count($items))
                . '</label><select class="form-control" style="max-width:600px">';
            foreach ($items as $id => $course) {
                $html .= self::course_option($id, $course, true);
            }
            $html .= '</select></div>';
        }
        if (!empty($config['SmartCourse']) && is_array($config['SmartCourse'])) {
            list($smart, $groups) = self::smart_groups($config);
            $html .= '<div class="form-group"><label class="control-label">'
                . sprintf(self::t('HELP_COURSES_LABEL_SMART', 'SmartCourse — &laquo;smart&raquo; courses (%d):'), count($smart))
                . '</label><select class="form-control" style="max-width:600px">';
            foreach ($groups as $label => $ids) {
                $html .= '<optgroup label="' . self::esc($label) . '">';
                foreach ($ids as $id) {
                    $html .= self::course_option($id, $smart[$id], true);
                }
                $html .= '</optgroup>';
            }
            $html .= '</select><p class="help-block">'
                . self::t('HELP_SMART_COURSES_HELP', 'Started by the same <code>start_wash()</code> — the smart course id is passed. Like in the LG app, the module first <b>downloads</b> the course into the washer (<code>washer/courseUpdate</code>, waits for <code>washer/workList</code>) and only then sends Start; the <code>Course</code> slot (the <code>Course</code> field of the course record) and <code>SmartCourse</code> (this id) are filled automatically. This chain was built from the app code and has not been verified on a real washer.')
                . '</p></div>';
        }
        if ($html === '') {
            return self::t('HELP_COURSES_NONE', '<h4>Courses</h4><p>This device type config has no <code>Course</code>/<code>SmartCourse</code> lists.</p>');
        }
        return self::t('HELP_COURSES_TITLE', '<h4>Courses of this device</h4>') . $html
            . '<p class="help-block">' . self::t('HELP_COURSES_NOTE', 'There may be no separate &laquo;My program&raquo; course in the lists — then parameters are overridden on top of the regular course. The tooltip on an item shows the course default parameter values.') . '</p>';
    }

    private static function value_select($name, $def)
    {
        $label = self::param_label($name, self::label($def['label'] ?? ''));
        $html = '<div class="form-group"><label class="control-label"><code>' . self::esc($name) . '</code>'
            . ($label !== '' ? ' — ' . self::esc($label) : '') . ':</label>';
        $options = self::sorted((array)($def['option'] ?? array()));
        $html .= '<select class="form-control" style="max-width:600px">';
        foreach ($options as $code => $text) {
            $text = is_scalar($text) ? (string)$text : '';
            $html .= '<option value="' . self::esc($code) . '" title="' . self::esc($text) . '">'
                . self::esc($code) . ' — ' . self::esc(self::label($text)) . '</option>';
        }
        return $html . '</select></div>';
    }

    private static function bit_table($config, $name, $def)
    {
        $html = '<p><code>' . self::esc($name) . '</code>'
            . (self::param_label($name) !== '' ? ' (' . self::esc(self::param_label($name)) . ')' : '')
            . self::t('HELP_BITS_MID', ' — not a single value but bit flags that add up (the sum of enabled bits is passed):</p>')
            . '<table class="table table-striped" style="max-width:600px"><tr><th>' . self::esc(self::t('HELP_TH_BIT', 'Bit')) . '</th><th>'
            . self::esc(self::t('HELP_TH_VALUE', 'Value')) . '</th><th>' . self::esc(self::t('HELP_TH_FLAG', 'Flag')) . '</th></tr>';
        $names = array();
        foreach ((array)($def['option'] ?? array()) as $bit) {
            $flag = (string)($bit['value'] ?? '');
            $names[] = $flag;
            $flag_label = self::lg_label($config['Value'][$flag]['label'] ?? '');
            if ($flag_label === '') {
                $flag_label = self::param_label($flag, self::label($config['Value'][$flag]['label'] ?? ''));
            }
            if ($flag_label === '') {
                $flag_label = self::camel_label($flag);
            }
            $start = (int)($bit['startbit'] ?? 0);
            $html .= '<tr><td>' . $start . '</td><td>' . (1 << $start) . '</td><td><code>' . self::esc($flag) . '</code> — '
                . self::esc($flag_label) . '</td></tr>';
        }
        $html .= '</table>';
        if (in_array('RemoteStart', $names)) {
            $html .= sprintf(self::t('HELP_INITIAL_REMOTE_NOTE', '<p class="help-block">By default the module enables the <code>InitialBit</code> and <code>RemoteStart</code> bits (<code>%s=3</code>); the rest come from the course defaults or explicitly from <code>$params</code> by flag name (<code>\'%s\' =&gt; 1</code>) or as a whole byte.</p>'),
                self::esc($name), self::esc($names[0]));
        }
        if (in_array('ChildLock', $names)) {
            $html .= self::t('HELP_CHILDLOCK_NOTE', '<p class="help-block"><code>ChildLock</code> — child lock on the washer panel: it is a read-only status, there is no remote unlock command. If polling shows it enabled, <code>start_wash()</code> does not send Start.</p>');
        }
        return $html;
    }

    private static function section_params($config)
    {
        $html = self::t('HELP_PARAMS_TITLE', '<h4>Program parameters</h4>');
        $template = self::start_template($config);
        if (!$template) {
            return $html . self::t('HELP_PARAMS_NO_TEMPLATE', '<p>The config has no <code>ControlWifi.action.OperationStart.data</code> template — starting a program with parameters for this type is not described in the module.</p>');
        }
        $html .= sprintf(self::t('HELP_PARAMS_TEMPLATE', '<p>Start command data is built from template <code>%s</code>. Each <code>{{...}}</code> slot comes from <code>$params</code>, otherwise from the course defaults, otherwise 0.</p>'), self::esc($template));
        foreach (self::slots($template) as $slot) {
            if ($slot == 'Course' || $slot == 'SmartCourse') {
                continue;
            }
            $def = $config['Value'][$slot] ?? null;
            $type = is_array($def) ? ($def['type'] ?? '') : '';
            if ($type == 'Enum') {
                $html .= self::value_select($slot, $def);
            } else if ($type == 'Bit') {
                $html .= self::bit_table($config, $slot, $def);
            } else if ($type == 'Range') {
                $html .= '<p><code>' . self::esc($slot) . '</code>'
                    . (self::param_label($slot) !== '' ? ' (' . self::esc(self::param_label($slot)) . ')' : '')
                    . sprintf(self::t('HELP_PARAM_RANGE', ' — number from %s to %s (default %s).</p>'),
                        self::esc($def['option']['min'] ?? '?'), self::esc($def['option']['max'] ?? '?'), self::esc($def['default'] ?? 0));
            } else {
                $html .= '<p><code>' . self::esc($slot) . self::t('HELP_PARAM_NUMBER_ONLY', '</code> — number; the config has no value descriptions.</p>');
            }
        }
        return $html;
    }

    private static function section_examples($config, $device_id)
    {
        $html = self::t('HELP_EXAMPLES_TITLE', '<h4>Call examples for this device</h4>');
        $lines = array();
        $template = self::start_template($config);
        $slots = $template ? self::slots($template) : array();
        foreach (array('Course', 'SmartCourse') as $key) {
            if (!$slots || empty($config[$key]) || !is_array($config[$key])) {
                continue;
            }
            $items = self::sorted($config[$key]);
            $id = key($items);
            $course = current($items);
            $lines[] = '// ' . $key . ' ' . $id . ': ' . self::label($course['name'] ?? $id);
            $lines[] = 'callMethodSafe("LGsmartthinq.start_wash", array(' . $device_id . ', ' . $id . '));';
            $over = array();
            foreach (($course['function'] ?? array()) as $f) {
                $v = $f['value'] ?? '';
                if (count($over) < 2 && in_array($v, $slots) && ($config['Value'][$v]['type'] ?? '') == 'Enum') {
                    $over[] = "    '" . $v . "' => " . (int)($f['default'] ?? 0) . ',';
                }
            }
            if ($over) {
                $lines[] = self::t('HELP_EXAMPLE_OVERRIDE', '// same with parameter overrides (the rest - course defaults)');
                $lines[] = 'callMethodSafe("LGsmartthinq.start_wash", array(' . $device_id . ', ' . $id . ', array(';
                $lines = array_merge($lines, $over);
                $lines[] = ')));';
            }
            $lines[] = '';
        }
        $smart = self::smart_actions($config);
        $actions_all = $config['ControlWifi']['action'] ?? array();
        foreach ($actions_all as $name => $action) {
            $method = self::$ACTION_METHODS[$name] ?? null;
            if ($name == 'OperationStop') {
                $lines[] = 'callMethodSafe("LGsmartthinq.pause_wash", array(' . $device_id . '));' . self::t('HELP_EXAMPLE_PAUSE', '  // pause (same OperationStop command)');
                if (isset($actions_all['OperationStart'])) {
                    $lines[] = 'callMethodSafe("LGsmartthinq.resume_wash", array(' . $device_id . '));' . self::t('HELP_EXAMPLE_RESUME', '  // resume from PAUSE (Start with data from monitoring)');
                }
            }
            if ($method && $method != 'start_wash') {
                $lines[] = 'callMethodSafe("LGsmartthinq.' . $method . '", array(' . $device_id . '));  // ' . $name;
            } else if (!$method && isset($smart[$name])) {
                $lines[] = 'callMethodSafe("LGsmartthinq.start_smart_mode", array(' . $device_id . ", '" . $smart[$name] . "'));  // " . $name
                    . self::t('HELP_EXAMPLE_SMART_SUFFIX', ' (ready start with its own parameters from the model config)');
            }
        }
        if (!$lines) {
            return $html . self::t('HELP_EXAMPLES_NONE', '<p>This device type config has no actions called by the module.</p>');
        }
        return $html . '<pre>' . self::esc(implode("\n", $lines)) . '</pre>'
            . self::t('HELP_EXAMPLES_NOTE', '<p class="help-block">Other ways to run (linked property, button on the tab) are above.</p>');
    }

    # Допустимые значения поля опроса одной строкой: Enum - "код = текст", Range - диапазон
    private static function value_summary($config, $name)
    {
        $def = $config['Value'][$name] ?? null;
        if (!is_array($def)) {
            return '';
        }
        $type = $def['type'] ?? '';
        if ($type == 'Enum') {
            $parts = array();
            foreach (self::sorted((array)($def['option'] ?? array())) as $code => $text) {
                $parts[] = $code . ' = ' . self::label(is_scalar($text) ? $text : '');
            }
            return implode('; ', $parts);
        }
        if ($type == 'Range') {
            return sprintf(self::t('HELP_VALUE_RANGE', 'number %s..%s'), $def['option']['min'] ?? '?', $def['option']['max'] ?? '?');
        }
        if ($type == 'Bit') {
            return self::t('HELP_VALUE_BITS', 'bit flags (see above)');
        }
        if ($type == 'Reference') {
            return sprintf(self::t('HELP_VALUE_REFERENCE', 'code from list %s'), implode(', ', (array)($def['option'] ?? array())));
        }
        return '';
    }

    private static function section_monitoring($config)
    {
        $protocol = $config['Monitoring']['protocol'] ?? null;
        if (!is_array($protocol) || !$protocol) {
            return '';
        }
        $html = self::t('HELP_MONITORING_TITLE', '<h4>What the device poll reads (the &laquo;Data&raquo; tab)</h4>')
            . '<table class="table table-striped"><tr><th>' . self::esc(self::t('HELP_TH_PROPERTY', 'Property')) . '</th><th>'
            . self::esc(self::t('HELP_TH_BYTE', 'Byte')) . '</th><th>' . self::esc(self::t('HELP_TH_WHAT', 'What it is')) . '</th><th>'
            . self::esc(self::t('HELP_TH_VALUES', 'Values')) . '</th></tr>';
        foreach ($protocol as $field) {
            if (!is_array($field) || !isset($field['value'])) {
                continue;
            }
            $name = $field['value'];
            $html .= '<tr><td><code>' . self::esc($name) . '</code></td><td>' . self::esc($field['startByte'] ?? '')
                . '</td><td>' . self::esc(self::param_label($name, (string)($field['_comment'] ?? ''))) . '</td><td>'
                . self::esc(self::value_summary($config, $name)) . '</td></tr>';
        }
        return $html . self::t('HELP_MONITORING_NOTE', '</table><p class="help-block">Bit fields (<code>Option1</code>, <code>Option2</code>) are expanded into separate properties named after the flags.</p>');
    }
}
