<?php

namespace App\Console\Commands;

use App\Domain\Admin\AdminPhone;
use App\Models\Admin;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;

final class CreateAdmin extends Command
{
    protected $signature = 'admin:create';

    protected $description = 'Create an admin account using a private password prompt';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Run this command in an interactive terminal.');

            return self::FAILURE;
        }

        $phone = AdminPhone::normalize((string) $this->ask('Phone number'));

        if ($phone === null) {
            $this->error('Enter a valid phone number.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (at least 12 characters)', false);

        if (mb_strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            $this->error('Use at least 12 characters and at most 72 bytes.');

            return self::FAILURE;
        }

        if ($password !== $this->secret('Confirm password', false)) {
            $this->error('Passwords do not match.');

            return self::FAILURE;
        }

        try {
            Admin::query()->create(['phone' => $phone, 'password' => $password]);
        } catch (UniqueConstraintViolationException) {
            $this->error('An admin already uses that phone number.');

            return self::FAILURE;
        }

        $this->info('Admin account created.');

        return self::SUCCESS;
    }
}
