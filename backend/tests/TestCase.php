<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Mail;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'mail.default' => 'array',
            'mail.mailers.array.transport' => 'array',
            'mail.to' => null,
            'mail.cc' => null,
            'mail.bcc' => null,
        ]);
        Mail::forgetMailers();
    }
}
