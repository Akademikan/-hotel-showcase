<?php

declare(strict_types=1);

namespace App\Controller;

use React\Http\Message\Response;

final class HealthController
{
    public function handle(): Response
    {
        return Response::json([
            'status' => 'healthy'
        ]);
    }
}
