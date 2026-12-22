<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Controllers;

use App\Application\WidgetSummary;
use App\Infrastructure\I18n\Translator;
use Illuminate\Http\JsonResponse;

/** Adaptador de entrada HTTP de los widgets externos (Glance). */
final class WidgetController
{
    public function summary(WidgetSummary $summary): JsonResponse
    {
        $data = $summary->execute();
        $data['projects'] = array_map(Translator::translateErrorIn(...), $data['projects']);

        return response()->json($data);
    }
}
