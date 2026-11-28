<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    // Permite `$this->authorize(...)` en los controladores (policies por modelo).
    use AuthorizesRequests;
}
