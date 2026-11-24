<?php

namespace App\Http\Resources\RequestType;

use Illuminate\Http\Resources\Json\ResourceCollection;

class RequestTypeCollection extends ResourceCollection
{
    public function toArray($request)
    {
        return [
            'request_types' => $this->collection->map(fn ($type) => RequestTypeResource::map($type)),
            'meta' => [
                'pagination' => $this->paginationMeta(),
            ],
        ];
    }

    protected function paginationMeta()
    {
        return [
            'total' => $this->total(),
            'count' => $this->count(),
            'per_page' => $this->perPage(),
            'current_page' => $this->currentPage(),
            'total_pages' => $this->lastPage(),
        ];
    }
}
