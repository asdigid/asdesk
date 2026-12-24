<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreatePanelAdministrator extends Command
{
    protected $signature = 'asdig:admin:create';

    protected $description = 'Interactively create an ASDesk administrator';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Run this command interactively; passwords must not be passed as arguments.');

            return self::FAILURE;
        }

        do {
            $name = trim((string) $this->ask('Administrator name'));
            if ($name === '') {
                $this->error('Enter an administrator name to continue.');
                if (! $this->input->isInteractive()) {
                    return self::FAILURE;
                }
            }
        } while ($name === '');
        $email = Str::lower(trim((string) $this->ask('Administrator email')));
        $password = $this->secret('Password (at least 12 characters)');
        $confirmation = $this->secret('Confirm password');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $confirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:254', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'max:1024', 'confirmed'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $user = new User;
        $user->name = $name;
        $user->email = $email;
        $user->password = $password;
        $user->is_admin = true;
        $user->is_active = true;
        $user->save();

        $this->info('Administrator created. No password was printed.');

        return self::SUCCESS;
    }
}
