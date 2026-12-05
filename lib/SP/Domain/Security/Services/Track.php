<?php

declare(strict_types=1);
/**
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Domain\Security\Services;

use Exception;
use SP\Domain\Common\Providers\Address;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Log\LoggerInterface;
use SP\Domain\Core\Log\NullLogger;
use SP\Domain\Common\Services\Service;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Security\Dtos\TrackRequest;
use SP\Domain\Security\Models\Track as TrackModel;
use SP\Domain\Security\Ports\TrackRepository;
use SP\Domain\Security\Ports\TrackService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Database\Dtos\QueryResult;

use function SP\__u;

/**
 * Class Track
 */
final class Track extends Service implements TrackService
{
    private const TIME_TRACKING              = 600;
    private const TIME_TRACKING_MAX_ATTEMPTS = 10;
    private const TIME_SLEEP                 = 0.25;

    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        private readonly TrackRepository $trackRepository,
        private readonly RequestService  $request,
        private readonly LoggerInterface $logger = new NullLogger()
    ) {
        parent::__construct($config, $eventDispatcher, $context);
    }


    /**
     * @throws InvalidArgumentException
     */
    public function buildTrackRequest(string $source): TrackRequest
    {
        $time = time() - self::TIME_TRACKING;
        return new TrackRequest($time, $source, $this->request->getClientAddress());
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws NoSuchItemException
     */
    public function unlock(int $id): void
    {
        if ($this->trackRepository->unlock($id) === 0) {
            throw NoSuchItemException::info(__u('Track not found'));
        }
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function clear(): bool
    {
        return $this->trackRepository->clear();
    }

    /**
     * Comprobar los intentos de login
     *
     * @return bool True if the attempt limit has been reached
     * @throws Exception
     */
    public function checkTracking(TrackRequest $trackRequest, bool $delay = true): bool
    {
        try {
            $attempts = $this->trackRepository->getTracksForClientFromTime($this->buildTrackFrom($trackRequest))
                                              ->getNumRows();

            if ($attempts >= self::TIME_TRACKING_MAX_ATTEMPTS) {
                if (!$delay) {
                    return true;
                }

                $delaySeconds = (int)(self::TIME_SLEEP * $attempts);

                $this->eventDispatcher->notify(
                    'track.delay',
                    new Event(
                        $this,
                        EventMessage::build()
                            ->addDescription(
                                sprintf(
                                    __u('Attempts exceeded (%d/%d)'),
                                    $attempts,
                                    self::TIME_TRACKING_MAX_ATTEMPTS
                                )
                            )
                            ->addDetail(__u('Seconds'), (string)$delaySeconds)
                    )
                );

                $this->logger->debug('Tracking delay: ' . $delaySeconds . 's');

                sleep($delaySeconds);

                return true;
            }
        } catch (Exception $e) {
            throw $e;
        }

        return false;
    }

    private function buildTrackFrom(TrackRequest $trackRequest): TrackModel
    {
        return new TrackModel([
                                  'ipv4' => $trackRequest->getIpv4(),
                                  'ipv6' => $trackRequest->getIpv6(),
                                  'source' => $trackRequest->getSource(),
                                  'userId' => $trackRequest->getUserId(),
                                  'time' => $trackRequest->getTime()
                              ]);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function add(TrackRequest $trackRequest): int
    {
        $result = $this->trackRepository->add($this->buildTrackFrom($trackRequest));

        $this->eventDispatcher->notify(
            'track.add',
            new Event(
                $this,
                EventMessage::build()->addDescription($this->request->getClientAddress(true))
            )
        );

        return $result->getLastId();
    }

    /**
     * @param ItemSearchDto $itemSearchData
     * @return QueryResult
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        return $this->trackRepository->search($itemSearchData, time() - self::TIME_TRACKING);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function countForUserAndSourceFromTime(int $userId, string $source, int $time): int
    {
        return $this->trackRepository->countForUserAndSourceFromTime($userId, $source, $time);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function addUserTrack(int $userId, string $source): int
    {
        $ipv4 = null;
        $ipv6 = null;
        $address = $this->request->getClientAddress();

        if ($address !== '') {
            try {
                $binary = Address::toBinary($address);

                if (strlen($binary) === 4) {
                    $ipv4 = $binary;
                } else {
                    $ipv6 = $binary;
                }
            } catch (InvalidArgumentException) {
                // Non-IP or empty client address in CLI/test execution does not prevent user-scoped tracking
            }
        }

        return $this->trackRepository->add(
            new TrackModel([
                'userId' => $userId,
                'source' => $source,
                'ipv4' => $ipv4,
                'ipv6' => $ipv6,
            ])
        )->getLastId();
    }
}
