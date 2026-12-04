<?php

namespace App\Enums;

enum PlanStatus: string
{
    case Active = 'active';
    case Legacy = 'legacy';
    case Archived = 'archived';
}
