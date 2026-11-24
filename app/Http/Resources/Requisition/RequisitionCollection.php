<?php

namespace App\Http\Resources\Requisition;

use Illuminate\Http\Resources\Json\ResourceCollection;

class RequisitionCollection extends ResourceCollection
{
    public function toArray($request)
    {
        return [
            'requisitions' => $this->collection->map(fn ($requisition) => RequisitionResource::map($requisition)),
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
