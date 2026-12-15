<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasColumn('users','email')) Schema::table('users',function(Blueprint $t){$t->string('email')->nullable()->unique()->after('username');$t->timestamp('email_verified_at')->nullable()->after('email');});
  if (!Schema::hasTable('household_invitations')) Schema::create('household_invitations',function(Blueprint $t){
   $t->id();$t->foreignId('household_id')->constrained()->cascadeOnDelete();$t->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
   $t->string('email')->nullable();$t->string('role',32);$t->json('permissions')->nullable();$t->string('token_hash',64)->unique();
   $t->timestamp('expires_at');$t->timestamp('accepted_at')->nullable();$t->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
   $t->timestamp('revoked_at')->nullable();$t->timestamps();$t->index(['household_id','expires_at']);
  });
 }
 public function down(): void { Schema::dropIfExists('household_invitations'); if(Schema::hasColumn('users','email')) Schema::table('users',function(Blueprint $t){$t->dropUnique(['email']);$t->dropColumn(['email','email_verified_at']);}); }
};
