<?php

namespace App\Enums;

enum StockMovementType: string
{
    case StockIn = 'stock_in';
    case ProductionOut = 'production_out';
    case ReturnIn = 'return_in';
    case ShowroomIn = 'showroom_in';
    case ShowroomSaleOut = 'showroom_sale_out';
    case Adjustment = 'adjustment';
}
