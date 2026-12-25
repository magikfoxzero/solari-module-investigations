<?php

namespace NewSolari\Investigations\Controllers;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Investigations\Support\CanvasMask;

/** Both controllers of the module answer through CanvasMask, so that no route can forget it. */
trait AnswersWithMaskedCanvas
{
    /** The canvas as the request's user may see it; a new one each time: what it knows is this user's, now. */
    private function canvasMask(): CanvasMask
    {
        return new CanvasMask($this->getPlugin(), $this->getAuthenticatedUser(request()));
    }

    /** @param  array<string, mixed>  $additional */
    protected function successResponse(mixed $result = null, int $code = 200, array $additional = []): JsonResponse
    {
        return parent::successResponse($this->canvasMask()->answer($result), $code, $additional);
    }

    /**
     * What of $fields the user may write to the node or connection (CanvasMask::writable()); a 403 for text
     * about a record they may not read.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function writableOrRefuse(InvestigationNode|InvestigationConnection $row, array $fields): array
    {
        return $this->canvasMask()->writable($row, $fields)
            ?? throw new HttpResponseException($this->errorResponse('You do not have access to what is written about this entity', 403));
    }

    /** A 403 unless the user may take every one of these off the case (CanvasMask::removable()). */
    private function refuseUnremovable(Investigation $investigation, InvestigationNode|InvestigationConnection ...$rows): void
    {
        $mask = $this->canvasMask();
        foreach ($rows as $row) {
            if (! $mask->removable($investigation, $row)) {
                throw new HttpResponseException($this->errorResponse('You do not have access to what is written about this entity', 403));
            }
        }
    }

    /** A 403 unless the user may read every one of these: a node's record, the records at both ends of a connection. */
    private function refuseUnreadable(InvestigationNode|InvestigationConnection ...$rows): void
    {
        $mask = $this->canvasMask();
        foreach ($rows as $row) {
            if (! $mask->canRead($row)) {
                throw new HttpResponseException($this->errorResponse('You do not have access to this entity', 403));
            }
        }
    }
}
