<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Redesign R5: bulk-order batches and order comments.
 *
 * - order_batches: one row per bulk order (a batch key unique per contract). Each order the bulk
 *   order places carries the batch id, so the whole batch has one comment thread.
 * - order_comments: a comment on ONE order or on ONE batch (exactly one of the two is set), with an
 *   audience fixed at posting. Composite same-contract keys make the database itself refuse a
 *   comment on another contract's order or batch. Edits and deletes are audited by the model.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('placed_by_membership_id');
            $table->string('batch_key', 36);
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
            $table->unique(['contract_id', 'batch_key']);
            $table->foreign(['contract_id', 'placed_by_membership_id'], 'order_batches_contract_person_fk')
                ->references(['contract_id', 'id'])->on('contract_user')->restrictOnDelete();
        });

        Schema::table('order_details', function (Blueprint $table) {
            $table->unsignedBigInteger('order_batch_id')->nullable();
            $table->foreign(['contract_id', 'order_batch_id'], 'order_details_contract_batch_fk')
                ->references(['contract_id', 'id'])->on('order_batches')->restrictOnDelete();
            $table->index('order_batch_id');
        });

        Schema::create('order_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('order_batch_id')->nullable();
            $table->string('author_type', 10);
            $table->unsignedBigInteger('author_id');
            $table->string('visibility', 20);
            $table->text('body');
            $table->timestamp('edited_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['contract_id', 'id']);
            $table->index(['order_id', 'id']);
            $table->index(['order_batch_id', 'id']);
            $table->foreign(['contract_id', 'order_id'], 'order_comments_contract_order_fk')
                ->references(['contract_id', 'id'])->on('lunar_orders')->restrictOnDelete();
            $table->foreign(['contract_id', 'order_batch_id'], 'order_comments_contract_batch_fk')
                ->references(['contract_id', 'id'])->on('order_batches')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            alter table order_comments add constraint order_comments_one_target_check
                check ((order_id is not null and order_batch_id is null) or (order_id is null and order_batch_id is not null));
            alter table order_comments add constraint order_comments_visibility_check
                check (visibility in ('person_and_admins', 'client_admins', 'internal'));
            alter table order_comments add constraint order_comments_author_check check (author_type in ('staff', 'client'));
            alter table order_comments add constraint order_comments_body_check check (char_length(body) between 1 and 2000);
            alter table order_comments add constraint order_comments_client_audience_check
                check (author_type = 'staff' or visibility = 'person_and_admins');
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('order_comments');
        Schema::table('order_details', function (Blueprint $table) {
            $table->dropForeign('order_details_contract_batch_fk');
            $table->dropColumn('order_batch_id');
        });
        Schema::dropIfExists('order_batches');
    }
};
