<?php

namespace App\Contracts;

interface HostingAccountFormExtension
{
    /** @return list<string> */
    public function adminFields(): array;
}
