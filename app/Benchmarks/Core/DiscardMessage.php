<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

use Spoolrail\Spoolrail\Contracts\MessageHandler;
use Spoolrail\Spoolrail\Message;

class DiscardMessage implements MessageHandler
{
    public function handle(Message $_message): void {}
}
