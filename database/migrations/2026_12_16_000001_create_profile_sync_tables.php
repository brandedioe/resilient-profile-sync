<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('upstream_accounts', function(Blueprint $t){$t->id();$t->string('name')->unique();$t->string('queue')->default('refresh-default');$t->timestamps();});
  Schema::create('profiles', function(Blueprint $t){
   $t->id();$t->foreignId('upstream_account_id')->nullable()->constrained()->nullOnDelete();
   $t->string('username')->unique();$t->unsignedBigInteger('likes')->nullable();$t->unsignedBigInteger('revision')->default(0);
   $t->json('profile_data')->nullable();$t->timestamp('last_attempt_at')->nullable();$t->timestamp('last_successful_refresh_at')->nullable();
   $t->timestamp('last_error_at')->nullable();$t->string('last_error_code')->nullable();$t->text('last_error_message')->nullable();
   $t->boolean('refresh_pending')->default(false);$t->timestamp('pending_since')->nullable();$t->timestamps();
   $t->index(['refresh_pending','last_successful_refresh_at']);
  });
  Schema::create('profile_refresh_attempts', function(Blueprint $t){
   $t->id();$t->foreignId('profile_id')->constrained()->cascadeOnDelete();$t->string('job_uuid')->nullable()->index();
   $t->unsignedInteger('attempt_number')->default(1);$t->string('status');$t->unsignedSmallInteger('http_status')->nullable();
   $t->unsignedInteger('duration_ms')->nullable();$t->unsignedBigInteger('revision')->nullable();$t->text('error_detail')->nullable();$t->timestamps();
  });
 }
 public function down(): void {Schema::dropIfExists('profile_refresh_attempts');Schema::dropIfExists('profiles');Schema::dropIfExists('upstream_accounts');}
};
