<?php

namespace Aedart\Http\Api\Resources\Relations;

use Aedart\Contracts\Http\Api\Resources\Relations\Exceptions\RelationReferenceException as RelationReferenceExceptionInterface;
use Aedart\Contracts\Http\Api\Resources\Relations\RelationReference;
use Aedart\Http\Api\Resources\ApiResource;
use Aedart\Http\Api\Resources\Relations\Exceptions\CannotInvokeCallback;
use Aedart\Http\Api\Resources\Relations\Exceptions\RelationReferenceException;
use Aedart\Http\Api\Traits\ApiResourceRegistrarTrait;
use Aedart\Utils\Str;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Base Relation Reference
 *
 * @template P of Model Parent model that contains relation
 * @template L of Model|Collection Loaded relation
 * @template R of Request
 *
 * @implements RelationReference<P, L, R>
 *
 * @see RelationReference
 *
 * @author Alin Eugen Deac <aedart@gmail.com>
 * @package Aedart\Http\Api\Resources\Relations
 */
abstract class BaseRelationReference implements RelationReference
{
    use ApiResourceRegistrarTrait;
    use Concerns\PrimaryKey;
    use Concerns\Label;
    use Concerns\ResourceType;
    use Concerns\SelfLink;
    use Concerns\AdditionalFormatting;

    /**
     * Default value to use when relation not loaded
     *
     * @var callable(static $relationReference): mixed|mixed
     */
    protected $defaultValue = null;

    /**
     * Callback to be applied on loaded relation
     *
     * @var callable|null
     */
    protected $whenLoadedCallback = null;

    /**
     * Current request
     *
     * @var Request|null
     */
    protected Request|null $request = null;

    /**
     * Returns the Api Resource's assigned Eloquent model,
     * that contains the target relation
     *
     * @var P|null
     */
    protected Model|null $model = null;

    /**
     * Creates a new relation reference
     *
     * @param  \Aedart\Http\Api\Resources\ApiResource|mixed  $resource
     * @param  string  $relation Name of eloquent model relation
     */
    public function __construct(
        protected mixed $resource,
        protected string $relation
    ) {
    }

    /**
     * @inheritDoc
     */
    public function toValue(): mixed
    {
        $relation = $this->getEagerLoadedRelation();

        // Return the "default" value when relation is not
        // loaded in the eloquent model
        if (!isset($relation)) {
            return $this->resolveDefaultValue();
        }

        // Apply callback on relation and resolve the value
        // this relation reference represents.
        return $this->applyWhenLoaded($relation);
    }

    /**
     * @inheritDoc
     */
    public function whenLoaded(callable $callback): static
    {
        $this->whenLoadedCallback = $callback;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function otherwise(mixed $default = null): static
    {
        return $this->defaultTo($default);
    }

    /**
     * @inheritDoc
     */
    public function defaultTo(mixed $default = null): static
    {
        $this->defaultValue = $default;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function withRequest($request): static
    {
        $this->request = $request;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getRequest()
    {
        return $this->request;
    }

    /**
     * @inheritDoc
     */
    public function getApiResource()
    {
        return $this->resource;
    }

    /**
     * @inheritDoc
     */
    public function getModel()
    {
        if (isset($this->model)) {
            return $this->model;
        }

        /** @var P|null $resource */
        $resource = $this->getApiResource()->resource;

        return $this->model = $resource;
    }

    /**
     * Set the Eloquent model that contains the target relation.
     *
     * When none is given, then {@see getModel()} will default
     * to API resource's assigned eloquent model
     *
     * @param P $model
     *
     * @return self
     */
    public function usingModel($model): static
    {
        $this->model = $model;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getEagerLoadedRelation()
    {
        $relation = $this->getRelationName();
        $parent = $this->getModel();

        if (!isset($parent)) {
            return null;
        }

        /** @var L|null $nested */
        $nested = $this->loadNestedRelation($parent, $relation);

        return $nested;
    }

    /**
     * @inheritDoc
     */
    public function getRelationName(): string
    {
        return $this->relation;
    }

    /*****************************************************************
     * Default Formatting of Loaded Model(s)
     ****************************************************************/

    /**
     * Formats a single relation model, when relation is loaded
     *
     * @see whenLoaded
     * @see formatSingleLoadedModel
     *
     * @return self
     */
    public function asSingleModel(): static
    {
        /** @psalm-suppress InvalidArgument L is assumed to be a single model */
        return $this->whenLoaded([$this, 'formatSingleLoadedModel']);
    }

    /**
     * Formats multiple related models, when relation is loaded
     *
     * @see whenLoaded
     * @see formatMultipleLoadedModels
     *
     * @return self
     */
    public function asMultipleModels(): static
    {
        /** @psalm-suppress InvalidArgument L is assumed to be a collection */
        return $this->whenLoaded([$this, 'formatMultipleLoadedModels']);
    }

    /**
     * Formats a single relation model as this reference's value
     *
     * @param  Model  $related
     * @param  BaseRelationReference  $relationReference
     *
     * @return mixed Formatted reference value
     *
     * @throws RelationReferenceExceptionInterface
     */
    public function formatSingleLoadedModel(Model $related, BaseRelationReference $relationReference): mixed
    {
        // Obtain the relation's primary identifier and return it directly,
        // when relation must be formatted as a primitive value.
        $identifier = $this->resolveIdentifier($related, $relationReference->getPrimaryKeyName(), $relationReference);

        if ($relationReference->mustReturnRawIdentifier()) {
            return $identifier;
        }

        // Format reference's value. Obtain attributes to be displayed.
        $output = $this->addRelatedModelPrimaryKey([], $identifier, $related, $relationReference);

        // Add label, if needed
        $output = $this->addLabel($output, $related, $relationReference);

        // Show Resource Type, if needed
        $output = $this->addResourceType($output, $related, $relationReference);

        // Show self link,...
        $output = $this->addSelfLink($output, $related, $relationReference);

        // Finally, apply an evt. "additional" callback that allows developer
        // to add or change the final output entirely.
        return $this->applyAdditionalFormatting($output, $related, $relationReference);
    }

    /**
     * Formats a multiple related model as this reference's value
     *
     * @param  Collection  $related
     * @param  BaseRelationReference  $relationReference
     *
     * @return array List of reference values, one for each related model
     */
    public function formatMultipleLoadedModels(Collection $related, BaseRelationReference $relationReference): array
    {
        return $related->map(function (Model $model) use ($relationReference) {
            return $relationReference->formatSingleLoadedModel($model, $relationReference);
        })->toArray();
    }

    /*****************************************************************
     * Internals
     ****************************************************************/

    /**
     * Invokes the "when loaded" callback on given relation
     *
     * @param L $loadedRelation
     *
     * @return mixed
     *
     * @throws RelationReferenceExceptionInterface
     */
    protected function applyWhenLoaded(Model|Collection $loadedRelation): mixed
    {
        $whenLoaded = $this->whenLoadedCallback;

        if (!is_callable($whenLoaded)) {
            throw new CannotInvokeCallback(sprintf(
                '"When loaded" callback is not callable, for "%s" relation in %s Api Resource',
                $this->getRelationName(),
                optional($this->getApiResource())->type() ?? 'unknown'
            ));
        }

        return $whenLoaded($loadedRelation, $this);
    }

    /**
     * Resolves the default value
     *
     * @return mixed
     */
    protected function resolveDefaultValue(): mixed
    {
        $value = $this->defaultValue;

        if (is_callable($value)) {
            return $value($this);
        }

        return $value;
    }

    /**
     * Find the corresponding Api Resource for given related eloquent model, or fail
     *
     * @param  Model  $relation
     * @param  static|null $relationReference  [optional]
     *
     * @return ApiResource
     *
     * @throws RelationReferenceExceptionInterface
     */
    protected function findApiResourceOrFail(Model $relation, BaseRelationReference|null $relationReference = null): ApiResource
    {
        $resourceClass = $this->getApiResourceRegistrar()->get($relation);

        if (!isset($resourceClass)) {
            $relationReference = $relationReference ?? $this;

            throw new RelationReferenceException(sprintf(
                'No matching Api Resource found for "%s" relation, in %s resource',
                $relationReference->getRelationName(),
                $relationReference->getApiResource()->type()
            ));
        }

        return $resourceClass::make($relation);
    }

    /**
     * Load nested relation from parent model
     *
     * @param  Model  $parent
     * @param  string  $relation Name of relation to load
     *
     * @return Model|Collection|null
     */
    protected function loadNestedRelation(Model $parent, string $relation)
    {
        // Skip if the requested relation is empty... (edge case)
        if (empty($relation)) {
            return null;
        }

        // By default, we assume that requested relation name is not a nested
        // relation and attempt to obtain it directly.
        $isNestedRelation = Str::contains($relation, '.');
        if ($parent->relationLoaded($relation) && !$isNestedRelation) {
            return $parent->getRelation($relation);
        }

        // If no relation was obtained, we check if requested relation contains a dot.
        // In such a case, it means that requested relation is a nested relation. We
        // must traverse the chain to get it.
        if ($isNestedRelation) {
            $relations = explode('.', $relation);

            // Get the name of the "top most" relation (parent). If it is loaded,
            // obtain it and attempt to load it's nested relation.
            $nested = array_shift($relations);

            if ($parent->relationLoaded($nested) && isset($parent->{$nested})) {
                return $this->loadNestedRelation($parent->getRelation($nested), implode('.', $relations));
            }
        }

        return null;
    }
}
