@extends('buyer.layout')

@section('content')
<section>
    <button class="no-print" onclick="window.print()">Print / Save PDF</button>
    <h1>Invoice {{ $invoice->number }}</h1>
    <p>{{ $invoice->document_date->format('Y-m-d') }} · Due {{ $invoice->due_date->format('Y-m-d') }}</p>
    <p>Buyer: {{ data_get($invoice->customer_snapshot,'name') }}</p>
    @if(data_get($invoice->terms_snapshot, 'sales_invoice_source.payment_mode') === 'cash_on_delivery')
        <p>Payment: Cash on Delivery · Payable immediately</p>
    @endif
    <div class="scroll"><table>
        <tr><th>Product</th><th>Quantity</th><th>Price</th><th>Total</th></tr>
        @foreach($invoice->items as $item)
            <tr><td>{{ data_get($item->product_snapshot,'name') }} {{ $item->description }}</td><td>{{ $item->quantity }}</td><td>{{ $item->unit_price }}</td><td>{{ $item->line_total }}</td></tr>
        @endforeach
    </table></div>
    <p>Subtotal {{ $invoice->subtotal }} · Discount {{ $invoice->discount_total }} · Tax {{ $invoice->tax_total }}</p>
    <h2>Total {{ $invoice->currency_code }} {{ $invoice->grand_total }}</h2>
    <p>{{ $invoice->notes }}</p>
</section>
@endsection
