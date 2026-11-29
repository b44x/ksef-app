<?php

namespace App\Mail;

use App\Models\Company;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Mail;

/**
 * The mailer a company's messages go through: the mail server set in Company settings, else the one in the environment
 * (MAIL_*). Settings made in the app win, because a desktop install has no .env to edit.
 */
final class CompanyMailer
{
    public static function for(Company $company): Mailer
    {
        $smtp = $company->smtp;
        if ($smtp === null || $smtp['host'] === '') {
            return Mail::mailer();
        }

        $mailer = Mail::build(self::config($smtp));
        $mailer->alwaysFrom($smtp['from_address'], $smtp['from_name'] ?: $company->name);

        return $mailer;
    }

    /**
     * @param  array{host: string, port: int, encryption: string, username: string|null, password: string|null, from_address: string, from_name: string|null}  $smtp
     * @return array<string, mixed>
     */
    public static function config(array $smtp): array
    {
        return [
            'transport' => 'smtp',
            'host' => $smtp['host'],
            'port' => $smtp['port'],
            // "ssl": the connection is encrypted from the start (port 465); "tls": it is upgraded (STARTTLS, port 587).
            'scheme' => $smtp['encryption'] === 'ssl' ? 'smtps' : 'smtp',
            'username' => $smtp['username'],
            'password' => $smtp['password'],
            'timeout' => 15,
            'auto_tls' => $smtp['encryption'] !== 'none',
        ];
    }
}
