<?php

use App\Models\NotificationTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $subject = 'Your money for bill {{ $name }}';
        NotificationTemplate::firstOrNew(['key' => 'bxbtcpay_refund'])->forceFill(['subject' => $subject, 'body' => "# $subject\n\nWe pay back **{{ \$amount }}**. Open the page below and say where it should go: a Bitcoin address or a Lightning invoice of your wallet.\n\n<div class=\"action\">\n<a class=\"button button-blue\" href=\"{{ \$url }}\">\nGet the money\n</a>\n</div>", 'enabled' => true, 'mail_enabled' => 'force', 'in_app_enabled' => 'choice_on', 'in_app_title' => $subject, 'in_app_body' => 'Say where it should go', 'in_app_url' => '{{ $url }}', 'edit_preference_message' => 'Tell me when money is paid back'])->save();
        Schema::create('ext_bxbtcpay_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('gateway_id')->nullable()->constrained('extensions')->nullOnDelete();
            $table->string('payment', 80)->unique();
            $table->decimal('amount', 12, 2);
            $table->decimal('paid', 12, 2)->nullable();
            $table->string('currency', 3);
            $table->string('link', 500);
            $table->string('refund', 500)->nullable();
            $table->string('state', 20)->index();
            $table->string('extra', 20)->nullable();
            $table->dateTime('until');
            $table->dateTime('looked_at')->nullable();
            $table->dateTime('booked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_bxbtcpay_payments');
        NotificationTemplate::where('key', 'bxbtcpay_refund')->delete();
    }
};
