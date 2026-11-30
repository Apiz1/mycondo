<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UnitTypeResource;
use App\Models\UnitType;

class UnitTypeController extends Controller
{
    public function index()
    {
        return UnitTypeResource::collection(UnitType::orderBy('name')->get());
    }
}