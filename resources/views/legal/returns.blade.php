@extends('layouts.app')

@section('meta_title', 'Return Policy | ' . config('app.name', 'Jostech Shop'))
@section('meta_description', 'Return policy for ' . config('app.name', 'Jostech Shop') . ': 7-day returns on unused items, faulty or wrong items replaced or refunded, refund timelines and how to start a return.')
@section('canonical_url', url('/returns'))

@section('content')
<div class="bg-paper min-h-screen">

    {{-- Header Banner --}}
    <div class="border-b border-line bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12 md:py-16">
            <div class="max-w-3xl">
                <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-soft border border-line text-xs font-bold text-ink mb-4">
                    <span class="w-1.5 h-1.5 rounded-full bg-accent"></span>
                    Legal Documentation
                </div>

                <h1 class="font-display font-extrabold text-3xl sm:text-4xl md:text-5xl tracking-tight text-ink mb-4">
                    Return Policy
                </h1>

                <p class="text-sm sm:text-base text-muted leading-relaxed mb-6">
                    This policy explains when you can return an item bought from {{ config('app.name') }},
                    how refunds are paid, who covers return shipping, and how to start a return.
                </p>

                <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-xs font-medium text-muted pt-4 border-t border-line">
                    <div>
                        <span class="text-ink font-bold">Effective Date:</span> {{ now()->format('F j, Y') }}
                    </div>
                    <span class="hidden sm:inline text-line">•</span>
                    <div>
                        <span class="text-ink font-bold">Last Updated:</span> {{ now()->format('F j, Y') }}
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Policy Content --}}
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
        <div class="max-w-3xl space-y-10 text-sm sm:text-base text-muted leading-relaxed">

            <section>
                <h2 class="font-display font-bold text-xl text-ink mb-3">1. Change-of-mind returns (7 days)</h2>
                <p>
                    You may return an item within <strong class="text-ink">7 days of delivery</strong> if it is
                    unused, undamaged, and in its original packaging with all accessories, manuals and
                    seals intact. Once we receive and inspect the item, we will refund the purchase price
                    of the item. Original delivery charges are not refunded for change-of-mind returns.
                </p>
            </section>

            <section>
                <h2 class="font-display font-bold text-xl text-ink mb-3">2. Faulty, damaged or wrong items</h2>
                <p>
                    If an item arrives faulty, damaged, or different from what you ordered, contact us
                    within <strong class="text-ink">48 hours of delivery</strong> with your order number and,
                    where possible, photos of the item and packaging. We will arrange a replacement or a
                    full refund, including any delivery charges you paid for that item. Items that develop
                    a fault after delivery are covered under the applicable manufacturer or shop warranty;
                    contact us and we will advise on repair, replacement or refund.
                </p>
            </section>

            <section>
                <h2 class="font-display font-bold text-xl text-ink mb-3">3. Items that cannot be returned</h2>
                <ul class="list-disc pl-6 space-y-2">
                    <li>Security or networking equipment that has been installed, configured, activated or used (for example CCTV cameras, alarm panels, access-control devices and electric-fence energizers), unless it is faulty.</li>
                    <li>Cable or wire that has been cut to length, and other consumables that have been opened or partly used.</li>
                    <li>Special-order items sourced or made specifically for you, unless faulty or not as ordered.</li>
                    <li>Items returned without their original packaging, accessories or proof of purchase, and items damaged through misuse, incorrect installation or power surges.</li>
                </ul>
            </section>

            <section>
                <h2 class="font-display font-bold text-xl text-ink mb-3">4. Refunds</h2>
                <p>
                    Approved refunds are paid to your <strong class="text-ink">original payment method</strong>;
                    where that is not possible (for example cash on delivery), we refund by
                    <strong class="text-ink">M-Pesa</strong> to the phone number on your order. Refunds are
                    processed within <strong class="text-ink">3–5 business days</strong> after we receive and
                    inspect the returned item. Your bank or mobile-money provider may take additional time
                    to post the funds.
                </p>
            </section>

            <section>
                <h2 class="font-display font-bold text-xl text-ink mb-3">5. Return shipping</h2>
                <p>
                    For change-of-mind returns, <strong class="text-ink">you cover the cost</strong> of
                    returning the item to us, and we recommend using a tracked courier service, as the item
                    remains your responsibility until it reaches us. For faulty, damaged or wrong items,
                    <strong class="text-ink">{{ config('app.name') }} covers the return shipping</strong> —
                    we will arrange collection or reimburse reasonable courier costs agreed with us in advance.
                </p>
            </section>

            <section>
                <h2 class="font-display font-bold text-xl text-ink mb-3">6. How to start a return</h2>
                <ol class="list-decimal pl-6 space-y-2">
                    <li>Contact us through our <a href="{{ route('legal.contact') }}" class="text-ink font-semibold underline">contact page</a>@if(config('mail.from.address')) or by email at <a href="mailto:{{ config('mail.from.address') }}" class="text-ink font-semibold underline">{{ config('mail.from.address') }}</a>@endif, quoting your order number and the reason for the return.</li>
                    <li>We will confirm whether the item is eligible and give you the return instructions and address. Please do not send items back before contacting us.</li>
                    <li>Pack the item securely in its original packaging, include all accessories and a copy of your invoice or order confirmation, and send it as instructed.</li>
                    <li>Once we receive and inspect the item, we will email you the outcome and process any refund within the timelines above.</li>
                </ol>
            </section>

            <section>
                <h2 class="font-display font-bold text-xl text-ink mb-3">7. Exchanges</h2>
                <p>
                    If you would like a different model or size, start a return as above and place a new
                    order for the replacement item. Any price difference will be charged or refunded
                    accordingly.
                </p>
            </section>

            <p class="pt-4 border-t border-line text-xs">
                This policy does not limit any rights you have under Kenyan consumer protection law.
                See also our <a href="{{ route('legal.terms') }}" class="text-ink font-semibold underline">Terms &amp; Conditions</a>
                and <a href="{{ route('legal.privacy') }}" class="text-ink font-semibold underline">Privacy Policy</a>.
            </p>

        </div>
    </div>
</div>
@endsection
