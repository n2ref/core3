<?php
namespace Rowan\Classes;

use Illuminate\Contracts\View\Factory;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Monolog\Handler\MissingExtensionException;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;


/**
 * Отправка email через компоненты Laravel (illuminate/mail + symfony/mailer).
 */
class Email extends System {

    /**
     * @var array
     */
    protected array $mail_data = [
        'from'       => '',
        'to'         => '',
        'subject'    => '',
        'body'       => '',
        'cc'         => '',
        'bcc'        => '',
        'importance' => 'NORMAL',
        'files'      => []
    ];


    /**
     * Добавление файла к письму
     * @param string $content
     * @param string $name
     * @param string $mime_type
     * @param int    $size
     * @return $this
     */
    public function attacheFile(string $content, string $name, string $mime_type, int $size = 0): self {

        $this->mail_data['files'][] = [
            'content'  => $content,
            'name'     => $name,
            'mimetype' => $mime_type,
            'size'     => $size
        ];

        return $this;
    }


    /**
     * Вставка\получение адреса получателя
     * @param string|array|null $to
     * @return $this|string|array
     */
    public function to(mixed $to = null): mixed {

        if ($to === null) {
            return $this->mail_data['to'];
        }

        $this->mail_data['to'] = $to;
        return $this;
    }


    /**
     * Вставка\получение адреса отправителя
     * @param string|array|null $from
     * @return $this|string|array
     */
    public function from(mixed $from = null): mixed {

        if ($from === null) {
            return $this->mail_data['from'];
        }

        $this->mail_data['from'] = $from;
        return $this;
    }


    /**
     * Вставка\получение темы письма
     * @param string|null $subject
     * @return $this|string
     */
    public function subject(?string $subject = null): mixed {

        if ($subject === null) {
            return $this->mail_data['subject'];
        }

        $this->mail_data['subject'] = $subject;
        return $this;
    }


    /**
     * Вставка\получение текста письма
     * @param string|null $body
     * @return $this|string
     */
    public function body(?string $body = null): mixed {

        if ($body === null) {
            return $this->mail_data['body'];
        }

        $this->mail_data['body'] = $body;
        return $this;
    }


    /**
     * Вставка\получение вторичных получателей письма
     * @param string|array|null $cc
     * @return $this|string|array
     */
    public function cc(mixed $cc = null): mixed {

        if ($cc === null) {
            return $this->mail_data['cc'];
        }

        $this->mail_data['cc'] = $cc;
        return $this;
    }


    /**
     * Вставка\получение скрытых получателей письма
     * @param string|array|null $bcc
     * @return $this|string|array
     */
    public function bcc(mixed $bcc = null): mixed {

        if ($bcc === null) {
            return $this->mail_data['bcc'];
        }

        $this->mail_data['bcc'] = $bcc;
        return $this;
    }


    /**
     * Вставка\получение важности письма
     * @param string|null $importance HIGH, NORMAL, LOW
     * @return $this|string
     */
    public function importance(?string $importance = null): mixed {

        if ($importance === null) {
            return $this->mail_data['importance'];
        }

        $this->mail_data['importance'] = $importance;
        return $this;
    }


    /**
     * Отправка письма
     * @return array
     * @throws MissingExtensionException
     */
    public function send(): array {

        try {
            if (empty($this->mail_data['to'])) {
                throw new \Exception($this->_('Не указан получатель письма'));
            }

            if (empty($this->mail_data['from'])) {
                $this->mail_data['from'] = $this->getDefaultFrom();
            }

            $to      = $this->mail_data['to'];
            $from    = $this->mail_data['from'];
            $subject = (string)$this->mail_data['subject'];
            $body    = (string)$this->mail_data['body'];
            $cc      = $this->mail_data['cc'];
            $bcc     = $this->mail_data['bcc'];
            $files   = $this->mail_data['files'];

            $mailer = $this->createMailer();

            $mailer->html($body, function (Message $message) use ($to, $from, $subject, $cc, $bcc, $files): void {

                [$from_email, $from_name] = $this->parseAddress($from);
                $message->from($from_email, $from_name);
                $message->subject($subject);

                foreach ($this->parseAddressList($to) as [$email, $name]) {
                    $message->to($email, $name);
                }

                foreach ($this->parseAddressList($cc) as [$email, $name]) {
                    $message->cc($email, $name);
                }

                foreach ($this->parseAddressList($bcc) as [$email, $name]) {
                    $message->bcc($email, $name);
                }

                foreach ($files as $file) {
                    $message->attachData($file['content'], $file['name'], [
                        'mime' => $file['mimetype'] ?? null,
                    ]);
                }
            });

            return ['ok' => true];

        } catch (\Throwable $e) {
            if ($this->log) {
                $this->log->error('Error send email: ' . $e->getMessage());
            }

            return ['error' => $e->getMessage()];
        }
    }


    /**
     * @return Mailer
     */
    private function createMailer(): Mailer {

        $views = new class implements Factory {
            public function exists($view) { return false; }
            public function file($path, $data = [], $mergeData = []) { throw new \RuntimeException('View factory is not available'); }
            public function make($view, $data = [], $mergeData = []) { throw new \RuntimeException('View factory is not available'); }
            public function share($key, $value = null) { }
            public function composer($views, $callback) { }
            public function creator($views, $callback) { }
            public function addNamespace($namespace, $hints) { }
            public function replaceNamespace($namespace, $hints) { }
        };

        return new Mailer('rowan', $views, $this->createTransport());
    }


    /**
     * @return TransportInterface
     */
    private function createTransport(): TransportInterface {

        $mail = $this->getMailConfig();

        $host = trim((string)($mail?->host ?? $mail?->server ?? ''));

        if ($host === '') {
            return new SendmailTransport();
        }

        $port = (int)($mail?->port ?? 25);
        $ssl  = strtolower(trim((string)($mail?->ssl ?? '')));
        $tls  = in_array($ssl, ['ssl', 'smtps', 'tls'], true) || $port === 465;

        $transport = new EsmtpTransport($host, $port, $tls);

        $username = trim((string)($mail?->username ?? ''));
        $password = (string)($mail?->password ?? '');

        if ($username !== '') {
            $transport->setUsername($username);
        }

        if ($password !== '') {
            $transport->setPassword($password);
        }

        return $transport;
    }


    /**
     * @return Config|null
     */
    private function getMailConfig(): ?Config {

        $system_mail = $this->config?->system?->mail;

        if ($system_mail instanceof Config) {
            return $system_mail;
        }

        $legacy_mail = $this->config?->mail;

        return $legacy_mail instanceof Config ? $legacy_mail : null;
    }


    /**
     * @return string
     */
    private function getDefaultFrom(): string {

        $mail = $this->getMailConfig();
        $from = trim((string)($mail?->from ?? ''));

        if ($from !== '') {
            return $from;
        }

        $host = $this->config?->system?->host ?: ($_SERVER['SERVER_NAME'] ?? 'localhost');
        $name = $this->config?->system?->name ?: $host;

        return "{$name} <noreply@{$host}>";
    }


    /**
     * @param mixed $value
     * @return array{0: string, 1: string}
     */
    private function parseAddress(mixed $value): array {

        if (is_array($value)) {
            return [
                (string)($value[0] ?? ''),
                (string)($value[1] ?? ''),
            ];
        }

        $value = trim((string)$value);

        if (preg_match('~^(.*)<([^>]+)>$~u', $value, $matches)) {
            return [trim($matches[2]), trim($matches[1])];
        }

        return [$value, ''];
    }


    /**
     * @param mixed $value
     * @return array
     */
    private function parseAddressList(mixed $value): array {

        if (empty($value)) {
            return [];
        }

        if (is_array($value)) {
            // Старый формат: [email, name]
            if (array_keys($value) === [0, 1] &&
                is_string($value[0]) &&
                is_string($value[1]) &&
                str_contains($value[0], '@') &&
                ! str_contains($value[1], '@')
            ) {
                return [[$value[0], $value[1]]];
            }

            $result = [];

            foreach ($value as $item) {
                $result = array_merge($result, $this->parseAddressList($item));
            }

            return $result;
        }

        $result = [];

        foreach (preg_split('~\s*,\s*~u', trim((string)$value)) as $address) {
            if ($address === '') {
                continue;
            }

            $result[] = $this->parseAddress($address);
        }

        return $result;
    }
}
