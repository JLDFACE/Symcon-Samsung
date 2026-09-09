<?php

/**
 * Samsung MDC – Configurator
 *
 * Durchsucht das Netzwerk nach Displays mit MDC-Schnittstelle und legt daraus
 * Geräteinstanzen an. Der Scan läuft parallel (nicht blockierend), ein /24
 * braucht dadurch rund zwei Sekunden statt mehrerer Minuten.
 *
 * MDC-Protokoll, live gegen eine Samsung QM65C verifiziert:
 *   Anfrage   AA <cmd> <id> <len> <daten…> <prüfsumme>
 *   Antwort   AA FF <id> <len> <ack> <cmd> <daten…> <prüfsumme>
 *   ack       0x41 = ACK, 0x4E = NAK
 *   prüfsumme Summe aller Bytes ab Index 1 ohne die Prüfsumme selbst, modulo 256
 *   Gesamtlänge der Antwort = 5 + len
 *
 * Im Standby beantwortet ein Display nur den Status; Modell, Seriennummer und
 * MAC quittiert es mit NAK. Alle Zusatzinfos sind deshalb optional.
 */
class SamsungTVConfigurator extends IPSModule
{
    private const DEVICE_MODULE_ID = '{CB543CA0-A203-6654-F8B5-3507A157CD68}';
    private const GUID_SOCKET      = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';

    // MDC-Kommandos
    private const CMD_STATUS  = 0x00;   // Power, Lautstärke, Stummschaltung, Quelle
    private const CMD_SERIAL  = 0x0B;   // Seriennummer (ASCII)
    private const CMD_VERSION = 0x0E;   // Firmware-Stand (ASCII)
    private const CMD_NETWORK = 0x1B;   // Netzwerkinfo, Unterkommando 0x81 = MAC
    private const CMD_MODEL   = 0x8A;   // Modellname (ASCII), z. B. "QM65C"

    private const SUB_MAC = 0x81;
    private const ACK     = 0x41;

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('ScanSubnet', '');
        $this->RegisterPropertyInteger('Port', 1515);

        $this->RegisterPropertyInteger('ConnectTimeoutMs', 800);
        $this->RegisterPropertyInteger('ReadTimeoutMs', 1200);
        $this->RegisterPropertyInteger('BatchSize', 256);
        $this->RegisterPropertyInteger('MaxHosts', 1024);

        $this->RegisterPropertyString('ManualIP', '');
        $this->RegisterPropertyInteger('ManualPort', 1515);

        $this->RegisterAttributeString('Discovered', '[]');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetStatus(102);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        if (!is_array($form)) {
            $form = ['elements' => [], 'actions' => []];
        }

        $detected = $this->DetectLocalSubnet();
        $hint = ($detected !== '')
            ? 'Erkanntes Netz der SymBox: ' . $detected . '. Feld leer lassen, um genau dieses zu durchsuchen.'
            : 'Das Netz der SymBox konnte nicht ermittelt werden – bitte ein Subnetz von Hand eintragen.';

        $this->FillFormField($form, 'SubnetHint', 'caption', $hint);
        $this->FillFormField($form, 'Devices', 'values', $this->LoadRows());

        return json_encode($form);
    }

    /**
     * Durchsucht das Subnetz und aktualisiert die Geräteliste.
     */
    public function Scan()
    {
        $port   = $this->NormalizePort($this->ReadPropertyInteger('Port'));
        $subnet = $this->GetScanSubnet();

        if ($subnet === '') {
            $this->ReportStatus('Kein Subnetz ermittelt. Bitte unter „Suchbereich" ein CIDR eintragen, z. B. 192.168.2.0/24.');
            return;
        }

        $maxHosts = max(1, $this->ReadPropertyInteger('MaxHosts'));
        $hosts    = $this->ExpandCIDR($subnet, $maxHosts);

        if ($hosts === []) {
            $this->ReportStatus('„' . $subnet . '" ergibt keine gültigen Hostadressen.');
            return;
        }

        $this->ShowProgress(true, 0, 'Suche läuft …');
        $this->ReportStatus(sprintf('Durchsuche %s (%d Adressen) auf Port %d …', $subnet, count($hosts), $port));

        $started = microtime(true);

        // Schritt 1: paralleler Verbindungstest – trennt die Handvoll offener Ports
        // vom Rest des Subnetzes, ohne auf jede tote Adresse einzeln zu warten.
        $sockets = $this->FindOpenPorts($hosts, $port);

        // Schritt 2: die offenen Verbindungen werden direkt weiterbenutzt. Die
        // Displays halten nur wenige MDC-Sitzungen gleichzeitig und geben eine
        // geschlossene erst nach einer Weile wieder frei – ein zweiter Verbindungs-
        // aufbau je Gerät wäre also spürbar.
        $rows  = [];
        $arp   = $this->ReadArpTable();
        $total = count($sockets);
        $index = 0;

        foreach ($sockets as $ip => $socket) {
            $this->ShowProgress(true, (int) (($index++ / max(1, $total)) * 100), 'Frage ' . $ip . ' ab …');

            $info = $this->QueryOpenSocket($socket);
            @fclose($socket);

            if ($info === null) {
                // Port offen, aber keine MDC-Antwort. Typischerweise sitzt dann
                // schon eine Instanz auf dem Display und belegt die Sitzung.
                // Nur in dem Fall wird die Zeile trotzdem gezeigt – sonst wäre es
                // irgendein fremder Dienst auf demselben Port.
                $mac      = $arp[$ip] ?? '';
                $existing = $this->FindExistingInstance($ip, $port, $mac);
                if ($existing === 0) {
                    continue;
                }

                $info        = $this->EmptyInfo();
                $info['mac'] = $mac;
                $rows[]      = $this->BuildRow($ip, $port, $info, true);
                continue;
            }

            if ($info['mac'] === '' && isset($arp[$ip])) {
                $info['mac'] = $arp[$ip];
            }

            $rows[] = $this->BuildRow($ip, $port, $info);
        }

        usort($rows, static function ($a, $b) {
            return strnatcasecmp($a['model'] . $a['address'], $b['model'] . $b['address']);
        });

        $this->WriteAttributeString('Discovered', json_encode($rows));
        $this->ShowProgress(false, 100, '');

        $this->ReportStatus(sprintf(
            '%d Display%s gefunden (%d offene Ports geprüft, %.1f s).',
            count($rows),
            count($rows) === 1 ? '' : 's',
            $total,
            microtime(true) - $started
        ));

        $this->UpdateFormField('Devices', 'values', json_encode($rows));
    }

    /**
     * Trägt ein Display von Hand ein – auch dann, wenn es gerade nicht antwortet.
     */
    public function AddManual()
    {
        $ip   = trim($this->ReadPropertyString('ManualIP'));
        $port = $this->NormalizePort($this->ReadPropertyInteger('ManualPort'));

        if ($ip === '') {
            $this->ReportStatus('Bitte eine IP-Adresse eintragen.');
            return;
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $this->ReportStatus('„' . $ip . '" ist keine gültige IPv4-Adresse.');
            return;
        }

        $rows = $this->LoadRows();
        foreach ($rows as $row) {
            if ($row['address'] === $ip && (int) $row['port'] === $port) {
                $this->ReportStatus($ip . ' steht bereits in der Liste.');
                return;
            }
        }

        $info = $this->QueryDevice($ip, $port);
        if ($info === null) {
            // Bewusst trotzdem aufnehmen: so lässt sich ein Display eintragen,
            // das noch nicht hängt oder gerade stromlos ist.
            $info = $this->EmptyInfo();
            $this->ReportStatus($ip . ' antwortet nicht auf MDC und wurde als „nicht erreichbar" eingetragen.');
        } else {
            $arp = $this->ReadArpTable();
            if ($info['mac'] === '' && isset($arp[$ip])) {
                $info['mac'] = $arp[$ip];
            }
            $this->ReportStatus($ip . ' hinzugefügt: ' . ($info['model'] !== '' ? $info['model'] : 'Samsung Display') . '.');
        }

        $rows[] = $this->BuildRow($ip, $port, $info);
        $this->WriteAttributeString('Discovered', json_encode($rows));
        $this->UpdateFormField('Devices', 'values', json_encode($rows));
    }

    /**
     * Leert die Liste, ohne Instanzen anzufassen.
     */
    public function ClearList()
    {
        $this->WriteAttributeString('Discovered', '[]');
        $this->UpdateFormField('Devices', 'values', json_encode([]));
        $this->ReportStatus('Liste geleert. Angelegte Instanzen bleiben bestehen.');
    }

    /**
     * Öffnet alle Adressen gleichzeitig und wartet per stream_select darauf,
     * welche den Port annehmen. Blockiert dadurch nur einmal statt je Adresse.
     *
     * Liefert die offenen Verbindungen als [IP => Socket]; der Aufrufer fragt
     * darüber direkt weiter ab und schließt sie danach.
     */
    private function FindOpenPorts(array $hosts, int $port): array
    {
        $batchSize = max(16, min(512, $this->ReadPropertyInteger('BatchSize')));
        $timeoutMs = max(100, $this->ReadPropertyInteger('ConnectTimeoutMs'));

        $open  = [];
        $total = count($hosts);
        $done  = 0;

        foreach (array_chunk($hosts, $batchSize) as $chunk) {
            $open += $this->ConnectBatch($chunk, $port, $timeoutMs);

            $done += count($chunk);
            $this->ShowProgress(true, (int) (($done / $total) * 100), sprintf('Verbindungstest %d/%d …', $done, $total));
        }

        return $open;
    }

    private function ConnectBatch(array $hosts, int $port, int $timeoutMs): array
    {
        $pending = [];
        foreach ($hosts as $ip) {
            $socket = @stream_socket_client(
                'tcp://' . $ip . ':' . $port,
                $errno,
                $errstr,
                0,
                STREAM_CLIENT_ASYNC_CONNECT | STREAM_CLIENT_CONNECT
            );
            if ($socket === false) {
                continue;
            }
            stream_set_blocking($socket, false);
            $pending[(int) $socket] = ['socket' => $socket, 'ip' => $ip];
        }

        $open     = [];
        $deadline = microtime(true) + ($timeoutMs / 1000);

        while ($pending !== []) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }

            $read   = null;
            $write  = array_column($pending, 'socket');
            $except = $write;

            $selected = @stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1) * 1000000));
            if ($selected === false || $selected === 0) {
                break;
            }

            // Ein fehlgeschlagener Connect wird ebenfalls beschreibbar gemeldet –
            // erst stream_socket_get_name() unterscheidet Erfolg von Ablehnung.
            foreach ($write as $socket) {
                $key = (int) $socket;
                if (@stream_socket_get_name($socket, true) !== false) {
                    // Offen lassen: der Aufrufer stellt darüber die MDC-Abfrage.
                    $open[$pending[$key]['ip']] = $socket;
                } else {
                    @fclose($socket);
                }
                unset($pending[$key]);
            }

            foreach ($except as $socket) {
                $key = (int) $socket;
                if (isset($pending[$key])) {
                    @fclose($socket);
                    unset($pending[$key]);
                }
            }
        }

        foreach ($pending as $entry) {
            @fclose($entry['socket']);
        }

        return $open;
    }

    /**
     * Baut selbst eine Verbindung auf und fragt darüber ab. Wird für den
     * Handeintrag gebraucht; der Suchlauf benutzt QueryOpenSocket().
     */
    private function QueryDevice(string $ip, int $port): ?array
    {
        $connectTimeout = max(100, $this->ReadPropertyInteger('ConnectTimeoutMs')) / 1000;

        $socket = @stream_socket_client('tcp://' . $ip . ':' . $port, $errno, $errstr, $connectTimeout);
        if ($socket === false) {
            return null;
        }

        $info = $this->QueryOpenSocket($socket);
        @fclose($socket);

        return $info;
    }

    /**
     * Fragt ein Display über eine bereits offene Verbindung ab. Liefert null,
     * wenn dort kein gültiges MDC-Frame zurückkommt – entweder weil es kein
     * Samsung-Display ist oder weil dessen MDC-Sitzung schon belegt ist.
     *
     * Die Verbindung bleibt offen; das Schließen übernimmt der Aufrufer.
     */
    private function QueryOpenSocket($socket): ?array
    {
        $readTimeoutMs = max(200, $this->ReadPropertyInteger('ReadTimeoutMs'));

        stream_set_blocking($socket, false);

        $status = $this->MdcRequest($socket, self::CMD_STATUS, [], $readTimeoutMs);
        if ($status === null || strlen($status) < 4) {
            return null;
        }

        $info = $this->EmptyInfo();
        $info['reachable'] = true;
        $info['power']     = ord($status[0]) === 0x01;
        $info['volume']    = ord($status[1]);
        $info['mute']      = ord($status[2]) === 0x01;
        $info['source']    = ord($status[3]);

        // Ab hier alles optional: im Standby antwortet das Display mit NAK.
        $model = $this->MdcRequest($socket, self::CMD_MODEL, [], $readTimeoutMs);
        if ($model !== null) {
            $info['model'] = $this->CleanText($model);
        }

        $serial = $this->MdcRequest($socket, self::CMD_SERIAL, [], $readTimeoutMs);
        if ($serial !== null) {
            $info['serial'] = $this->CleanText($serial);
        }

        $firmware = $this->MdcRequest($socket, self::CMD_VERSION, [], $readTimeoutMs);
        if ($firmware !== null) {
            $info['firmware'] = $this->CleanText($firmware);
        }

        $network = $this->MdcRequest($socket, self::CMD_NETWORK, [self::SUB_MAC], $readTimeoutMs);
        if ($network !== null) {
            $info['mac'] = $this->ParseMac($network);
        }

        return $info;
    }

    private function EmptyInfo(): array
    {
        return [
            'reachable' => false,
            'power'     => false,
            'volume'    => 0,
            'mute'      => false,
            'source'    => 0,
            'model'     => '',
            'serial'    => '',
            'firmware'  => '',
            'mac'       => ''
        ];
    }

    /**
     * Schickt ein Kommando und liefert die Nutzdaten der Antwort,
     * oder null bei NAK, Zeitüberschreitung oder ungültigem Frame.
     */
    private function MdcRequest($socket, int $command, array $data, int $timeoutMs): ?string
    {
        if (@fwrite($socket, $this->MdcFrame($command, $data)) === false) {
            return null;
        }

        $frame = $this->MdcReadFrame($socket, $timeoutMs);
        if ($frame === null) {
            return null;
        }
        if ($frame['ack'] !== self::ACK || $frame['command'] !== $command) {
            return null;
        }

        return $frame['payload'];
    }

    private function MdcFrame(int $command, array $data): string
    {
        $checksum = $command + count($data);
        $frame    = sprintf('AA%02X00%02X', $command, count($data));

        foreach ($data as $byte) {
            $checksum += $byte;
            $frame    .= sprintf('%02X', $byte);
        }

        return pack('H*', $frame . sprintf('%02X', $checksum % 256));
    }

    private function MdcReadFrame($socket, int $timeoutMs): ?array
    {
        $buffer   = '';
        $deadline = microtime(true) + ($timeoutMs / 1000);

        while (microtime(true) < $deadline) {
            if (strlen($buffer) >= 4 && strlen($buffer) >= 5 + ord($buffer[3])) {
                break;
            }

            $chunk = @fread($socket, 256);
            if ($chunk === false) {
                break;
            }
            if ($chunk === '') {
                usleep(10000);
                continue;
            }
            $buffer .= $chunk;
        }

        if (strlen($buffer) < 5) {
            return null;
        }
        if (ord($buffer[0]) !== 0xAA || ord($buffer[1]) !== 0xFF) {
            return null;
        }

        $length   = ord($buffer[3]);
        $expected = 5 + $length;
        if ($length < 2 || strlen($buffer) < $expected) {
            return null;
        }

        $sum = 0;
        for ($i = 1; $i <= $expected - 2; $i++) {
            $sum += ord($buffer[$i]);
        }
        if (($sum % 256) !== ord($buffer[$expected - 1])) {
            return null;
        }

        return [
            'ack'     => ord($buffer[4]),
            'command' => ord($buffer[5]),
            'payload' => substr($buffer, 6, $length - 2)
        ];
    }

    /**
     * Das Display liefert die MAC als ASCII-Hex hinter dem Unterkommando 0x81.
     */
    private function ParseMac(string $payload): string
    {
        if (strlen($payload) < 13 || ord($payload[0]) !== self::SUB_MAC) {
            return '';
        }

        $hex = strtolower(substr($payload, 1, 12));
        if (!ctype_xdigit($hex)) {
            return '';
        }

        return implode(':', str_split($hex, 2));
    }

    private function CleanText(string $payload): string
    {
        return trim((string) preg_replace('/[^\x20-\x7E]/', '', $payload));
    }

    private function ReadArpTable(): array
    {
        $table = [];

        $raw = @file_get_contents('/proc/net/arp');
        if ($raw === false) {
            return $table;
        }

        foreach (preg_split('/\R/', $raw) as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) < 4) {
                continue;
            }
            if (!filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                continue;
            }

            $mac = strtolower($parts[3]);
            if ($mac === '00:00:00:00:00:00' || !preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/', $mac)) {
                continue;
            }
            $table[$parts[0]] = $mac;
        }

        return $table;
    }

    private function LoadRows(): array
    {
        $rows = json_decode($this->ReadAttributeString('Discovered'), true);
        return is_array($rows) ? $rows : [];
    }

    private function BuildRow(string $ip, int $port, array $info, bool $busy = false): array
    {
        $instanceID = $this->FindExistingInstance($ip, $port, $info['mac']);

        if ($info['model'] !== '') {
            $model = $info['model'];
        } elseif ($instanceID > 0) {
            // Nichts abfragbar, aber die Instanz kennen wir – deren Name sagt mehr.
            $model = IPS_GetName($instanceID);
        } else {
            $model = 'Samsung Display';
        }

        if ($busy) {
            $state = 'Sitzung belegt';
        } elseif (!$info['reachable']) {
            $state = 'nicht erreichbar';
        } else {
            $state = $info['power'] ? 'An' : 'Standby';
        }

        $row = [
            'model'      => $model,
            'address'    => $ip,
            'port'       => $port,
            'mac'        => ($info['mac'] !== '') ? $info['mac'] : '—',
            'serial'     => ($info['serial'] !== '') ? $info['serial'] : '—',
            'firmware'   => ($info['firmware'] !== '') ? $info['firmware'] : '—',
            'state'      => $state,
            'source'     => $info['power'] ? $this->SourceName($info['source']) : '—',
            'instanceID' => $instanceID
        ];

        if ($instanceID === 0) {
            // Der Client Socket muss mit in die Kette. RequireParent() im
            // Gerätemodul greift nur bei Anlage über die UI – erzeugt ein
            // Configurator die Instanz, bleibt ConnectionID sonst 0. Das sieht
            // nicht wie ein Fehler aus: die Instanz steht auf Status 102 und
            // zeigt die Anfangswerte ihrer Variablen, hat aber keine
            // Verbindung. Symcon meldet dazu nur „Erstellungsprozess
            // unvollständig, Gateway fehlt".
            $row['create'] = [
                [
                    'moduleID'      => self::DEVICE_MODULE_ID,
                    'name'          => $model . ' (' . $ip . ')',
                    'configuration' => [
                        'Host' => $ip,
                        'Port' => $port
                    ]
                ],
                [
                    'moduleID'      => self::GUID_SOCKET,
                    'name'          => 'Samsung Display Socket (' . $ip . ')',
                    'configuration' => [
                        'Host' => $ip,
                        'Port' => $port,
                        'Open' => false
                    ]
                ]
            ];
        }

        return $row;
    }

    /**
     * Sucht eine bereits angelegte Instanz. Die MAC hat Vorrang, damit ein
     * Display nach einem Wechsel der DHCP-Adresse nicht doppelt erscheint.
     */
    private function FindExistingInstance(string $ip, int $port, string $mac): int
    {
        $ids = IPS_GetInstanceListByModuleID(self::DEVICE_MODULE_ID);

        if ($mac !== '') {
            foreach ($ids as $id) {
                if ($this->ReadInstanceMac((int) $id) === $mac) {
                    return (int) $id;
                }
            }
        }

        foreach ($ids as $id) {
            $endpoint = $this->InstanceEndpoint((int) $id);
            if ($endpoint['host'] === $ip && $endpoint['port'] === $port) {
                return (int) $id;
            }
        }

        return 0;
    }

    private function ReadInstanceMac(int $instanceId): string
    {
        if (!IPS_InstanceExists($instanceId) || !function_exists('STV_GetMACAddress')) {
            return '';
        }

        $mac = @STV_GetMACAddress($instanceId);

        return is_string($mac) ? strtolower($mac) : '';
    }

    /**
     * Host und Port einer Geräteinstanz – notfalls aus dem darunterliegenden Socket.
     */
    private function InstanceEndpoint(int $instanceId): array
    {
        $host = '';
        $port = 0;

        if (!IPS_InstanceExists($instanceId)) {
            return ['host' => $host, 'port' => $port];
        }

        $host = (string) @IPS_GetProperty($instanceId, 'Host');
        $port = (int) @IPS_GetProperty($instanceId, 'Port');

        if ($host === '' || $port === 0) {
            $instance = IPS_GetInstance($instanceId);
            $parentId = isset($instance['ConnectionID']) ? (int) $instance['ConnectionID'] : 0;

            if ($parentId > 0 && IPS_InstanceExists($parentId)) {
                if ($host === '') {
                    $host = (string) @IPS_GetProperty($parentId, 'Host');
                }
                if ($port === 0) {
                    $port = (int) @IPS_GetProperty($parentId, 'Port');
                }
            }
        }

        return ['host' => trim($host), 'port' => $port];
    }

    private function SourceName(int $source): string
    {
        $names = [
            0x04 => 'S-Video',       0x08 => 'Component',    0x0C => 'AV1',
            0x0D => 'AV2',           0x0E => 'SCART1',       0x14 => 'PC',
            0x18 => 'DVI',           0x1E => 'BNC',          0x1F => 'DVI Video',
            0x20 => 'MagicInfo',     0x21 => 'HDMI 1',       0x22 => 'HDMI 1 (PC)',
            0x23 => 'HDMI 2',        0x24 => 'HDMI 2 (PC)',  0x25 => 'DisplayPort 1',
            0x26 => 'DisplayPort 2', 0x27 => 'DisplayPort 3', 0x28 => 'SDI 4',
            0x31 => 'HDMI 3',        0x32 => 'HDMI 3 (PC)',  0x33 => 'HDMI 4',
            0x34 => 'HDMI 4 (PC)',   0x35 => 'SDI 1',        0x36 => 'SDI 2',
            0x37 => 'SDI 3',         0x40 => 'TV',           0x50 => 'Plug-in-Modul',
            0x55 => 'HDBaseT',       0x56 => 'OCM',          0x60 => 'MagicInfo S',
            0x61 => 'Screen Mirroring', 0x62 => 'USB',       0x63 => 'URL Launcher',
            0x64 => 'IWB',           0x65 => 'Webbrowser',   0x66 => 'Remote Workspace',
            0x67 => 'Kiosk',         0x68 => 'Multi View',   0x69 => 'SmartView+'
        ];

        return $names[$source] ?? sprintf('Unbekannt (0x%02X)', $source);
    }

    private function GetScanSubnet(): string
    {
        $configured = trim($this->ReadPropertyString('ScanSubnet'));
        if ($configured !== '' && $this->IsValidCIDR($configured)) {
            return $configured;
        }

        $detected = $this->DetectLocalSubnet();

        return $this->IsValidCIDR($detected) ? $detected : '';
    }

    private function ReportStatus(string $text): void
    {
        $this->UpdateFormField('ScanStatus', 'caption', $text);
    }

    private function ShowProgress(bool $visible, int $percent, string $caption): void
    {
        $this->UpdateFormField('ScanProgress', 'visible', $visible);
        $this->UpdateFormField('ScanProgress', 'current', max(0, min(100, $percent)));
        if ($caption !== '') {
            $this->UpdateFormField('ScanProgress', 'caption', $caption);
        }
    }

    private function FillFormField(array &$form, string $name, string $parameter, $value): void
    {
        foreach (['elements', 'actions'] as $section) {
            if (!isset($form[$section]) || !is_array($form[$section])) {
                continue;
            }
            if ($this->FillFormFieldRecursive($form[$section], $name, $parameter, $value)) {
                return;
            }
        }
    }

    private function FillFormFieldRecursive(array &$items, string $name, string $parameter, $value): bool
    {
        foreach ($items as &$item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['name']) && $item['name'] === $name) {
                $item[$parameter] = $value;
                return true;
            }
            if (isset($item['items']) && is_array($item['items'])
                && $this->FillFormFieldRecursive($item['items'], $name, $parameter, $value)) {
                return true;
            }
        }

        return false;
    }

    private function NormalizePort(int $port): int
    {
        return ($port >= 1 && $port <= 65535) ? $port : 1515;
    }

    private function DetectLocalSubnet(): string
    {
        $entries = [];

        if (function_exists('Sys_GetNetworkInfo')) {
            $entries = array_merge($entries, $this->ExtractNetworkEntries(@Sys_GetNetworkInfo()));
        }
        if (function_exists('Sys_GetNetworkInfoEx')) {
            $entries = array_merge($entries, $this->ExtractNetworkEntries(@Sys_GetNetworkInfoEx()));
        }

        $fallback = '';
        foreach ($entries as $entry) {
            $cidr = $this->CidrFromEntry($entry);
            if ($cidr === '') {
                continue;
            }
            if ($this->EntryHasGateway($entry)) {
                return $cidr;
            }
            if ($fallback === '') {
                $fallback = $cidr;
            }
        }

        if ($fallback !== '') {
            return $fallback;
        }

        $ip = $this->GetFallbackIPv4();

        return ($ip !== '') ? $this->BuildCIDR($ip, '255.255.255.0', '') : '';
    }

    private function ExtractNetworkEntries($info): array
    {
        $entries = [];
        $this->CollectNetworkEntries($info, $entries, 0);

        return $entries;
    }

    private function CollectNetworkEntries($node, array &$entries, int $depth): void
    {
        if (!is_array($node)) {
            return;
        }
        if ($this->LooksLikeNetworkEntry($node)) {
            $entries[] = $node;
            return;
        }
        if ($depth >= 4) {
            return;
        }
        foreach ($node as $child) {
            $this->CollectNetworkEntries($child, $entries, $depth + 1);
        }
    }

    private function LooksLikeNetworkEntry($entry): bool
    {
        if (!is_array($entry)) {
            return false;
        }
        foreach (['IP', 'ip', 'Address', 'Addr', 'IPv4', 'IPv4Address', 'Host'] as $key) {
            if (isset($entry[$key])) {
                return true;
            }
        }

        return false;
    }

    private function EntryHasGateway($entry): bool
    {
        foreach (['Gateway', 'gateway', 'IPv4Gateway'] as $key) {
            if (!isset($entry[$key])) {
                continue;
            }
            $gateway = trim((string) $entry[$key]);
            if ($gateway !== '' && $gateway !== '0.0.0.0') {
                return true;
            }
        }

        return false;
    }

    private function CidrFromEntry($entry): string
    {
        if (!is_array($entry)) {
            return '';
        }

        $ip     = $this->FirstValue($entry, ['IP', 'ip', 'Address', 'Addr', 'IPv4', 'IPv4Address', 'Host']);
        $mask   = $this->FirstValue($entry, ['Subnet', 'SubnetMask', 'Netmask', 'Mask', 'IPv4Mask']);
        $prefix = $this->FirstValue($entry, ['Prefix', 'PrefixLength', 'CIDR']);

        if ($ip === '') {
            return '';
        }
        if (strpos($ip, '/') !== false) {
            [$ip, $suffix] = array_pad(explode('/', $ip, 2), 2, '');
            $ip = trim($ip);
            if ($prefix === '') {
                $prefix = trim($suffix);
            }
        }
        if ($mask === '' && $prefix === '') {
            $prefix = '24';
        }

        return $this->BuildCIDR($ip, $mask, $prefix);
    }

    private function BuildCIDR($ip, $mask, $prefix): string
    {
        if (!$this->IsUsableIPv4($ip)) {
            return '';
        }

        $prefix = trim((string) $prefix);
        if ($prefix === '' && $mask !== '') {
            $prefix = (strpos($mask, '.') !== false)
                ? (string) $this->NetmaskToCidr($mask)
                : (string) (int) $mask;
        }

        $prefixInt = (int) $prefix;
        if ($prefixInt <= 0 || $prefixInt > 32) {
            return '';
        }

        $ipLong = ip2long($ip);
        if ($ipLong === false) {
            return '';
        }

        return long2ip($ipLong & (-1 << (32 - $prefixInt))) . '/' . $prefixInt;
    }

    private function NetmaskToCidr($mask): int
    {
        $maskLong = ip2long($mask);
        if ($maskLong === false) {
            return -1;
        }
        if ($maskLong < 0) {
            $maskLong += 4294967296;
        }

        $bits = str_pad(decbin($maskLong), 32, '0', STR_PAD_LEFT);

        return preg_match('/^1*0*$/', $bits) ? substr_count($bits, '1') : -1;
    }

    private function IsValidCIDR($cidr): bool
    {
        $parts = explode('/', trim((string) $cidr));
        if (count($parts) !== 2) {
            return false;
        }
        if (!$this->IsUsableIPv4(trim($parts[0]))) {
            return false;
        }

        $prefix = (int) trim($parts[1]);

        return ($prefix >= 8 && $prefix <= 32);
    }

    private function IsUsableIPv4($ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        return !($ip === '0.0.0.0' || strpos($ip, '127.') === 0 || strpos($ip, '169.254.') === 0);
    }

    private function FirstValue($entry, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($entry[$key]) && $entry[$key] !== '') {
                return (string) $entry[$key];
            }
        }

        return '';
    }

    private function GetFallbackIPv4(): string
    {
        $host = isset($_SERVER['SERVER_ADDR'])
            ? (string) $_SERVER['SERVER_ADDR']
            : (string) gethostbyname(gethostname());

        return $this->IsUsableIPv4($host) ? $host : '';
    }

    /**
     * Hostadressen eines CIDR-Blocks ohne Netz- und Broadcastadresse.
     */
    private function ExpandCIDR(string $cidr, int $limit): array
    {
        $parts = explode('/', trim($cidr));
        if (count($parts) !== 2) {
            return [];
        }

        $baseLong = ip2long(trim($parts[0]));
        $prefix   = (int) $parts[1];
        if ($baseLong === false || $prefix < 8 || $prefix > 32) {
            return [];
        }

        $hostBits = 32 - $prefix;
        $netLong  = $baseLong & (-1 << $hostBits);
        $size     = 1 << $hostBits;

        if ($size <= 2) {
            // /31 und /32 haben keine gesonderte Netz- bzw. Broadcastadresse.
            $hosts = [];
            for ($i = 0; $i < $size; $i++) {
                $hosts[] = long2ip($netLong + $i);
            }
            return $hosts;
        }

        $hosts = [];
        for ($i = 1; $i < $size - 1 && count($hosts) < $limit; $i++) {
            $hosts[] = long2ip($netLong + $i);
        }

        return $hosts;
    }
}
