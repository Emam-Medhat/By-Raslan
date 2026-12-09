<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Orders\Services\OrderService;
use Illuminate\Http\Response;
use Illuminate\View\View;

class ShopController
{
    public function __construct(private readonly OrderService $orders) {}

    public function show(): View
    {
        $branches = $this->orders->branches();
        return view('shop.index', compact('branches'));
    }

    public function track(string $token): View
    {
        $order = $this->orders->track($token);
        return view('shop.track', compact('order'));
    }

    public function embed(): Response
    {
        $js = "(()=>{const s=document.currentScript;const src=new URL(s.src,location.href);const base=src.origin;const f=document.createElement('iframe');f.src=base+'/shop';f.style.width='100%';f.style.minHeight='900px';f.style.border='0';s.parentNode.insertBefore(f,s);})();";
        return response($js, 200, ['Content-Type' => 'application/javascript; charset=UTF-8']);
    }
}
