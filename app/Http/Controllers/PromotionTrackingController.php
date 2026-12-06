<?php

namespace App\Http\Controllers;

use App\Promotion\PromotionAttribution;
use App\Promotion\PromotionTracking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PromotionTrackingController extends Controller
{
    public function view(Request $request, PromotionAttribution $attribution, PromotionTracking $tracking): JsonResponse
    {
        [$click, $cookie] = $attribution->landing($request);
        $response = response()->json(['data' => $click ? $tracking->view($click) : null]);

        return $cookie === null ? $response : $response->withCookie($cookie);
    }

    public function pending(Request $request, PromotionTracking $tracking): JsonResponse
    {
        return response()->json(['data' => $tracking->pendingMeta($request->user())]);
    }

    public function acknowledge(Request $request, PromotionTracking $tracking): Response
    {
        $data = $request->validate(['ids' => 'required|array|list|max:25', 'ids.*' => 'required|string|regex:/\A[a-f0-9]{64}\z/']);
        $tracking->acknowledgeMeta($request->user(), $data['ids']);

        return response()->noContent();
    }
}
