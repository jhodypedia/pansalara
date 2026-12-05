<?php

namespace App\Http\Controllers;

use App\Support\ApiResponse;
use App\Support\Rbac\NavigationBuilder;
use App\Support\Tenancy\Principal;
use Illuminate\Http\JsonResponse;

/**
 * The permission-aware navigation payload.
 */
final class NavigationController extends Controller
{
    public function __construct(private readonly NavigationBuilder $navigation) {}

    public function show(): JsonResponse
    {
        /** @var Principal $principal */
        $principal = app(Principal::class);

        return ApiResponse::success($this->navigation->build($principal));
    }
}
