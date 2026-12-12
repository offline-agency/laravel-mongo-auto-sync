<?php

namespace OfflineAgency\MongoAutoSync\Traits;

use DateTime;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use LogicException;
use MongoDB\BSON\Int64;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\MongoAutoSync\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRelationshipException;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidRequestException;
use OfflineAgency\MongoAutoSync\Extensions\MongoCollection;
use OfflineAgency\MongoAutoSync\Helpers\RandomSampler;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use stdClass;

trait ModelAdditionalMethod
{
    /**
     * @var array<string, MDModel>|null
     */
    protected $mini_models;

    /**
     * @param  array<int, Model>  $models
     * @return Collection<int, static>
     */
    public function newCollection(array $models = [])
    {
        /** @var Collection<int, static> $collection */
        $collection = new MongoCollection($models);

        return $collection;
    }

    /**
     * @return array<string, mixed>
     */
    public function getItems(): array
    {
        $items = $this->items ?? [];
        if (! is_array($items)) {
            throw new InvalidConfigurationException('The $items property of '.static::class.' must be an array.');
        }

        return SyncHelper::attributes($items);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getMongoRelation(): array
    {
        $relations = $this->mongoRelation ?? [];
        if (! is_array($relations)) {
            throw new InvalidConfigurationException('The $mongoRelation property of '.static::class.' must be an array.');
        }

        $configured = [];
        foreach ($relations as $method => $relation) {
            if (! is_array($relation)) {
                throw new InvalidConfigurationException("The configuration of relationship '{$method}' in ".static::class.' must be an array.');
            }
            $configured[(string) $method] = SyncHelper::attributes($relation);
        }

        return $configured;
    }

    /**
     * Random models picked on the server ($sample) among the documents the model's query returns (global scopes,
     * soft deletes, projection, sort, skip, limit and options of its scopes, its connection, the open transaction),
     * in the order of that query and with their default $with relations eager loaded.
     *
     * @return mixed a model when one row is requested, a collection of models otherwise
     *
     * @throws InvalidRequestException when the number is not positive or the query returns fewer documents
     */
    public function getRandomRow(int $numberOfRandomRow = 0)
    {
        if ($numberOfRandomRow <= 0) {
            throw new InvalidRequestException('Invalid # of random record requested');
        }

        $query = $this->newQuery();
        if (! $query instanceof Builder) {
            throw new LogicException('getRandomRow() requires the MongoAutoSync Eloquent builder');
        }

        $results = RandomSampler::sample($query, $numberOfRandomRow);
        if ($results->count() < $numberOfRandomRow) {
            throw new InvalidRequestException('You have requested a number of record bigger than the count collection record ( '.$results->count().')');
        }

        if ($numberOfRandomRow == 1) {
            return $results->first();
        } else {
            return $results;
        }
    }

    /**
     * @return void
     *
     * @throws Exception
     */
    public function setMiniModels()
    {
        $miniModelList = $this->getUniqueMiniModelList();
        $this->mini_models = $this->populateMiniModels($miniModelList);
    }

    /**
     * @return array<string, MDModel>
     */
    public function getMiniModels()
    {
        return $this->mini_models ?? [];
    }

    /**
     * @return array<int, string>
     *
     * @throws InvalidConfigurationException
     */
    public function getUniqueMiniModelList()
    {
        $relationships = $this->getMongoRelation();

        $models = [];
        $embedded_object = [];

        foreach ($relationships as $method => $relationship) {
            $hasTarget = SyncHelper::hasTarget($relationship);
            if ($hasTarget) {
                $relationshipsContainsTarget = Arr::has($relationship, 'modelOnTarget');
                if ($relationshipsContainsTarget) {
                    $models[] = SyncHelper::toString(Arr::get($relationship, 'modelOnTarget'));
                    $embedded_object[$method] = $this->getObjWithRefId($method, $relationship);
                } else {
                    throw new InvalidConfigurationException('modelOnTarget not found on relationship '.$method.' array. Check your Model configuration '.get_class($this));
                }
            }
        }
        $this->setPartialGeneratedRequest($embedded_object);

        return array_unique($models);
    }

    /**
     * @param  array<int, string>  $miniModelList
     * @return array<string, MDModel>
     *
     * @throws Exception
     */
    public function populateMiniModels(array $miniModelList)
    {
        $miniModels = [];
        foreach ($miniModelList as $miniModel) {
            $miniModels[$miniModel] = $this->getFreshMiniModel($miniModel);
        }

        return $miniModels;
    }

    /**
     * @return MDModel
     *
     * @throws Exception
     */
    public function getFreshMiniModel(string $mini_model_path)
    {
        $embededModel = $this->getModelInstanceFromPath($mini_model_path);
        $items = $embededModel->getItems();
        foreach ($items as $key => $item) {
            $embededModel->$key = $this->castValueToBeSaved($key, $item, $mini_model_path);
        }

        return $embededModel;
    }

    /**
     * @param  mixed  $item  the field options from $items
     * @return array<string, mixed>|UTCDateTime|mixed|null
     *
     * @throws Exception
     */
    public function castValueToBeSaved(string $key, $item, string $mini_model_path)
    {
        $is_ML = SyncHelper::isML($item);
        $is_MD = SyncHelper::isMD($item);
        $is_array = $this->isArray($item);
        $is_carbon_date = $this->isCarbonDate($item);

        $value = $this->getObjValueToBeSaved($key, $mini_model_path);
        if ($is_ML) {
            return is_array($value) ? $value : SyncHelper::ml([], SyncHelper::toString($value));
        } elseif ($is_MD) {
            if (empty($value)) {
                return null;
            } else {
                if ($value instanceof UTCDateTime) {
                    return $value;
                }
                if ($value instanceof \DateTimeInterface) {
                    return new UTCDateTime($value);
                }

                return new UTCDateTime(new DateTime(SyncHelper::toString($value)));
            }
        } elseif ($is_carbon_date) {
            if ($value instanceof UTCDateTime) {
                return $value;
            }
            if ($value instanceof \DateTimeInterface) {
                return new UTCDateTime($value);
            }
            if (is_string($value) && ! is_numeric($value)) {
                return new UTCDateTime(new DateTime($value));
            }

            // a timestamp must be an integer number of milliseconds: numeric strings and floats are rejected, as
            // the driver did, instead of being read as milliseconds (Unix seconds would become a 1970 date)
            if ($value !== null && ! is_int($value) && ! $value instanceof Int64) {
                throw new InvalidRequestException(sprintf("Invalid date for '%s': expected a date string or an integer timestamp in milliseconds, got %s.", $key, is_string($value) ? 'a numeric string' : get_debug_type($value)));
            }

            return new UTCDateTime($value);
        } elseif ($is_array) {
            if ($value !== null && ! is_array($value) && ! $value instanceof Model) {
                throw new InvalidRequestException(sprintf("Invalid value for '%s': expected an array, got %s.", $key, get_debug_type($value)));
            }

            return is_null($value) ? [] : (is_array($value) ? $value : $value->getAttributes());
        } else {
            return $value;
        }
    }

    /**
     * @return MDModel
     */
    public function getModelInstanceFromPath(string $mini_model_path)
    {
        /** @var MDModel $instance */
        $instance = new $mini_model_path;

        return $instance;
    }

    /**
     * @param  bool  $rewrite_ref_id_key
     * @return mixed
     */
    public function getObjValueToBeSaved(string $key, string $mini_model_path, $rewrite_ref_id_key = true)
    {
        $key = $key === 'ref_id' && $rewrite_ref_id_key ? '_id' : $key;
        $target_additional_data = $this->getTargetAdditionalData();
        $request = $this->getRequest();

        $db_value = $this->getDbValue($key);

        if ($request === null) {
            return $db_value;
        }

        if (Arr::has($target_additional_data, $mini_model_path.'.'.$key)) {
            // target_additional_data, the 4th parameter of storeWithSync() / updateWithSync()
            return Arr::get($target_additional_data, $mini_model_path.'.'.$key);
        }

        // a request value the source did not store (a field that is not editable on update) is not copied: the
        // target gets what the source holds, as with background sync
        $item = $this->getItems()[$key] ?? null;
        $requestWrites = $item === null || SyncHelper::isFillable($item, $this->storesNewDocument ? 'add' : 'update');

        return $request->has($key) && $requestWrites ? $request->input($key) : $db_value;
        // TODO: Add default value from Item Model
    }

    /**
     * @return mixed
     */
    private function getDbValue(string $key)
    {
        return $this->$key;
    }

    /**
     * @return MDModel
     *
     * @throws InvalidConfigurationException
     */
    public function getEmbedModel(string $key)
    {
        $embedModels = $this->getMiniModels();

        if (Arr::has($embedModels, $key)) {
            /** @var MDModel $model */
            $model = Arr::get($embedModels, $key);

            return $model;
        } else {
            throw new InvalidConfigurationException('I cannot find an embedded model with key: '.$key.'. Check on your model configuration');
        }
    }

    /**
     * @param  array<string, mixed>  $relationship
     * @return string
     *
     * @throws InvalidRelationshipException
     */
    public function getObjWithRefId(string $method, array $relationship)
    {
        $objs = [];
        $type = $relationship['type'];

        $is_EO = SyncHelper::is_EO($type);
        $is_EM = SyncHelper::is_EM($type);

        if ($is_EO) {
            // The embedded mini model itself (it already carries ref_id), as in 3.x
            $objs[] = $this->getObjValueToBeSaved($method, '', false);
        } elseif ($is_EM) {
            $methodValue = $this->$method;
            if (! is_null($methodValue) && is_iterable($methodValue)) {
                /** @var iterable<int, object> $methodValue */
                foreach ($methodValue as $value) {
                    $obj = new stdClass;
                    /** @var object $value */
                    $obj->ref_id = $value->ref_id ?? null;
                    $objs[] = $obj;
                }
            }
        } else {
            throw new InvalidRelationshipException('Relationship '.$method.' type '.SyncHelper::toString($type).' is not valid! Possible values are: EmbedsMany and EmbedsOne');
        }

        $result = json_encode($objs);
        if ($result === false) {
            return '';
        }

        return $result;
    }
}
