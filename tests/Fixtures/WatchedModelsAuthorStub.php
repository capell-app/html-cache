<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Tests\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** A model a package records in its renders without registering it as a Capell model. */
final class WatchedModelsAuthorStub extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $table = 'watched_models_authors';

    protected $guarded = [];
}
