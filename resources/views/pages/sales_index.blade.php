@extends('layouts.app')

@section('title', 'Sales History')

@section('header')
    <div class="header-row">
        <h1>Sales History</h1>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <a class="btn" href="{{ route('sale') }}">New Sale</a>
        </div>
    </div>
@endsection

@section('content')
    <div class="panel">
        <h2>All sales</h2>
        <p style="color: var(--muted); margin-top:6px;">{{ auth()->user()->canAccessAbility('edit_sales') ? 'Search, view, reprint, or edit past sales.' : 'Search, view, or reprint past sales.' }}</p>
        @if($showingOwnSalesOnly ?? false)
            <div style="margin-top:8px; color:#0f766e; font-weight:700;">
                Showing your sales only.
            </div>
        @endif
        @isset($currentBusiness)
            @if($currentBusiness->subscription_status !== 'active')
                <div style="margin-top:8px; padding:8px 10px; border-radius:10px; background:#fff1f2; color:#991b1b; font-weight:700;">
                    Read-only mode: subscription inactive. Editing is disabled.
                </div>
            @endif
        @endisset

        @if(session('status'))
            <div role="status" style="margin-top:10px; color:#166534;">{{ session('status') }}</div>
        @endif

        <form method="GET" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:10px; margin-top:10px;">
            <input type="text" name="q" value="{{ request('q') }}" placeholder="Search sale number or customer" style="padding:10px; border-radius:10px; border:1px solid #e5e7eb;">
            <input type="date" name="date" value="{{ request('date') }}" style="padding:10px; border-radius:10px; border:1px solid #e5e7eb;">
            <button class="btn" type="submit" style="justify-content:center;">Filter</button>
        </form>

        <div style="margin-top:14px; overflow:auto;">
            <table style="width:100%; border-collapse:collapse; min-width:820px; font-size:14px;">
                <thead>
                    <tr style="background:#f7f7fb;">
                        <th style="text-align:left; padding:10px;">Sale #</th>
                        <th style="text-align:left; padding:10px;">Customer</th>
                        <th style="text-align:left; padding:10px;">Cashier</th>
                        <th style="text-align:right; padding:10px;">Total</th>
                        @if($canViewProfit ?? false)
                            <th style="text-align:right; padding:10px;">Profit</th>
                        @endif
                        <th style="text-align:left; padding:10px;">Payment</th>
                        <th style="text-align:left; padding:10px;">Date</th>
                        <th style="text-align:right; padding:10px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($sales as $sale)
                        <tr style="border-top:1px solid #e5e7eb;">
                            <td style="padding:10px; font-weight:700;">{{ $sale->sale_number }}</td>
                            <td style="padding:10px;">{{ $sale->customer_name ?? 'Walk-in' }}</td>
                            <td style="padding:10px;">{{ $sale->user->display_name ?? 'N/A' }}</td>
                            <td style="padding:10px; text-align:right;">KES {{ number_format($sale->total, 2) }}</td>
                            @if($canViewProfit ?? false)
                                <td style="padding:10px; text-align:right; font-weight:700; color:#166534;">
                                    KES {{ number_format((float) ($sale->profit_total ?? 0), 2) }}
                                </td>
                            @endif
                            <td style="padding:10px;">
                                @forelse($sale->payments as $payment)
                                    <div>{{ ucfirst($payment->method) }}@if($sale->payments->count() > 1) · KES {{ number_format($payment->amount, 2) }}@endif</div>
                                @empty N/A @endforelse
                            </td>
                            <td style="padding:10px;">{{ $sale->created_at->format('Y-m-d H:i') }}</td>
                            <td style="padding:10px; text-align:right;">
                                <a class="btn" style="padding:8px 12px; font-size:13px;" href="{{ route('sale.receipt', $sale) }}">Receipt</a>
                                @if(auth()->user()->canAccessAbility('edit_sales') && (!isset($currentBusiness) || $currentBusiness->subscription_status === 'active'))
                                    <a class="btn" style="padding:8px 12px; font-size:13px;" href="{{ route('sales.edit', $sale) }}">Edit</a>
                                    <form method="POST" action="{{ route('sales.destroy', $sale) }}" style="display:inline;" onsubmit="return confirm('Delete this sale? Products will be returned to stock and its payment records removed. This cannot be undone.');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn" type="submit" style="padding:8px 12px; font-size:13px; background:#b91c1c;">Delete</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ ($canViewProfit ?? false) ? 8 : 7 }}" style="padding:12px; text-align:center; color:var(--muted);">No sales found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($sales->hasPages())
            <div style="margin-top:12px;">
                {{ $sales->links('pagination.app') }}
            </div>
        @endif
    </div>
@endsection
