<?php

namespace App\Http\Resources;

use App\Services\MessageTemplateService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageTemplateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'channel' => $this->channel->value,
            'body' => $this->body,
            // Position in the approved display sequence (10, 20, ... 180); null for a name outside it.
            // Additive: older app versions ignore it.
            'sort_order' => MessageTemplateService::sortOrderFor($this->name),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
