<?php

namespace KaufmannDigital\CleverReach\Domain\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request;
use Neos\Flow\Annotations as Flow;
use KaufmannDigital\CleverReach\Exception\ApiRequestException;
use KaufmannDigital\CleverReach\Exception\AuthenticationFailedException;
use KaufmannDigital\CleverReach\Exception\CleverReachException;
use KaufmannDigital\CleverReach\Exception\NotFoundException;
use Neos\Cache\Frontend\StringFrontend;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Eel\FlowQuery\FlowQuery;
use Neos\Flow\Cache\CacheManager;
use GuzzleHttp\Psr7\Uri;

class CleverReachApiService
{

    #[Flow\InjectConfiguration]
    protected array $settings;

    /**
     * @var StringFrontend
     */
    protected $cache;

    #[Flow\Inject]
    protected CacheManager $cacheManager;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    /**
     * @var string
     */
    protected $apiToken;


    public function initializeObject(): void
    {
        $credentials = $this->settings['credentials'];
        try {
            $cr = $this->contentRepositoryRegistry->get(ContentRepositoryId::fromString('default'));
            $contentGraph = $cr->getContentGraph(WorkspaceName::forLive());
            $sitesAggregate = $contentGraph->findRootNodeAggregateByType(
                NodeTypeName::fromString('Neos.Neos:Sites')
            );
            $dsp = array_values($sitesAggregate->coveredDimensionSpacePoints->points)[0] ?? null;
            if ($dsp !== null) {
                $subgraph = $cr->getContentSubgraph(WorkspaceName::forLive(), $dsp);
                $sitesNode = $subgraph->findNodeById($sitesAggregate->nodeAggregateId);
                if ($sitesNode !== null) {
                    $configNode = (new FlowQuery([$sitesNode]))
                        ->find('[instanceof KaufmannDigital.CleverReach:Mixin.NodeWithCleverReachCredentials]')
                        ->get(0);
                    if (
                        $configNode instanceof Node
                        && !empty($configNode->getProperty('cleverReachClientId'))
                        && !empty($configNode->getProperty('cleverReachClientSecret'))
                    ) {
                        $credentials = [
                            'clientId' => $configNode->getProperty('cleverReachClientId'),
                            'clientSecret' => $configNode->getProperty('cleverReachClientSecret'),
                        ];
                    }
                }
            }
        } catch (\Exception $e) {
            // Fall back to Settings.yaml credentials
        }
        $this->apiToken = $this->authenticate($credentials);
    }


    /**
     * @return array
     */
    public function getGlobalAttributes(): array
    {
        try {
            $response = $this->fireRequest('GET', 'attributes');
            return $response !== false ? $response : [];
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Returns all groups
     *
     * @return array Groups as Array
     * @throws ApiRequestException
     * @throws NotFoundException
     */
    public function getGroups()
    {
        return $this->fireRequest('GET', 'groups.json');
    }

    /**
     * @param int $groupId
     * @return mixed
     * @throws ApiRequestException
     * @throws NotFoundException
     */
    public function getGroup(int $groupId)
    {
        return $this->fireRequest('GET', 'groups.json/' . $groupId);
    }

    /**
     * @param int $groupId
     * @return mixed
     */
    public function getGroupAttributes(int $groupId)
    {
        try {
            $response = $this->fireRequest('GET', 'groups.json/' . $groupId . '/attributes');
            return $response !== false ? $response : [];
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Returns all forms
     *
     * @return array Forms as Array
     */
    public function getForms()
    {
        return $this->fireRequest('GET', 'forms.json');
    }


    /**
     * Checks if $email is in group with $groupId
     *
     * @param string $email email to check
     * @param int $groupId group to check
     * @return bool
     * @throws ApiRequestException
     */
    public function isReceiverInGroup($email, $groupId)
    {
        try {
            $result = $this->fireRequest('GET', 'groups.json/' . $groupId . '/receivers/' . $email);
            return true;
        } catch (NotFoundException $e) {
            return false;
        }
    }

    /**
     * @param string $email
     * @param int $groupId
     * @return array
     * @throws ApiRequestException
     * @throws NotFoundException
     */
    public function getReceiverFromGroup(string $email, int $groupId)
    {
        return $this->fireRequest('GET', 'groups.json/' . $groupId . '/receivers/' . $email);
    }

    /**
     * Sends the Double-Opt-In E-Mail configured in $formId to $email
     *
     * @param string $email
     * @param integer $formId
     * @param array $doiData
     * @throws ApiRequestException
     * @throws NotFoundException
     */
    public function sendDoubleOptInMail($email, $formId, array $doiData)
    {
        $arguments = [
            'email' => $email,
            'doidata' => $doiData
        ];


        $this->fireRequest('POST', 'forms.json/' . $formId . '/send/activate', $arguments);
    }

    /**
     * Sends the Double-Opt-Out E-Mail configured in $formId to $email
     *
     * @param string $email
     * @param integer $formId
     * @param array $doiData
     * @throws ApiRequestException
     * @throws NotFoundException
     */
    public function sendDoubleOptOutMail($email, $formId, array $doiData)
    {
        $arguments = [
            'email' => $email,
            'doidata' => $doiData
        ];

        $this->fireRequest('POST', 'forms.json/' . $formId . '/send/deactivate', $arguments);
    }

    /**
     * Adds a new receiver to $groupId
     *
     * @param array $receiverData Array of receiverData. Key "email" is required (see CleverReach API Docs)
     * @param int $groupId
     * @param bool $activate
     * @throws ApiRequestException
     * @throws NotFoundException
     */
    public function addReceiver(array $receiverData, $groupId, $activate = true)
    {
        if ($activate !== true) {
            $receiverData['deactivated'] = time();
        }

        $this->fireRequest(
            'POST',
            'groups.json/' . $groupId . '/receivers/insert',
            [$receiverData]
        );
    }


    /**
     * Updates or adds a new receiver to $groupId
     *
     * @param array $receiverData Array of receiverData. Key "email" is required (see CleverReach API Docs)
     * @param int $groupId
     * @param bool $activate
     */
    public function addOrUpdateReceiver(array $receiverData, int $groupId, bool $activate = true): void
    {
        if ($activate !== true) {
            $receiverData['deactivated'] = time();
        }

        $this->fireRequest(
            'POST',
            'groups.json/' . $groupId . '/receivers/upsert',
            $receiverData
        );
    }

    /**
     * Remove a receiver tp $groupId
     * @param string $receiverIdOrEmail
     * @param int $groupId
     */
    public function removeReceiver(string $receiverIdOrEmail, int $groupId): void
    {
        $this->fireRequest(
            'DELETE',
            'groups.json/' . $groupId . '/receivers/' . $receiverIdOrEmail
        );
    }

    /**
     * Deactivate a receiver in a group
     * @param string $receiverIdOrEmail
     * @param int $groupId
     */
    public function deactivateReceiver(string $receiverIdOrEmail, int $groupId): void
    {
        $this->fireRequest(
            'PUT',
            'groups.json/' . $groupId . '/receivers/' . $receiverIdOrEmail . '/deactivate'
        );
    }


    /**
     * @param array $data
     * [
     *   "name" => "INTERNAL NAME",
     *   "subject" => "",
     *   "sender_name" => "",
     *   "sender_email" => "",
     *   "content" => [
     *     "type" => "html",
     *     "html" => ""
     *   ],
     *   "receivers" => [
     *     "groups" => [
     *       123456
     *     ]
     *   ],
     *   "settings" => [
     *     "editor" => "advanced"
     *   ],
     *   "tags" => [
     *     "setup_v2"
     *   ]
     * ]
     * @throws ApiRequestException
     * @throws GuzzleException
     * @throws NotFoundException
     */
    public function createMailing(array $data)
    {
        return $this->fireRequest('POST', 'mailings.json', $data);
    }

    public function updateMailing(string $id, array $data)
    {
        return $this->fireRequest('PUT', 'mailings.json/' . $id, $data);
    }

    /**
     * Authenticate against the API to get a valid JWT
     *
     * @param array $client
     * @return string JWT
     * @throws AuthenticationFailedException|GuzzleException
     */
    private function authenticate($client)
    {
        try {
            if (!isset($client['clientId']) || empty($client['clientId']) || !isset($client['clientSecret']) || empty($client['clientSecret'])) {
                throw new CleverReachException('clientId and clientSecret have to be defined!', 1635148090);
            }

            $cacheIdentifier = 'JWT_' . sha1(json_encode($client));
            if ($this->cache->has($cacheIdentifier) === true) {
                return $this->cache->get($cacheIdentifier);
            } else {
                $uri = new Uri($this->settings['oauthTokenEndpoint']);
                $result = $this->callUri('POST', $uri, [
                    'grant_type' => 'client_credentials',
                    'client_id' => $client['clientId'],
                    'client_secret' => $client['clientSecret'],
                ]);

                if (!isset($result['access_token']) || empty($result['access_token'])) {
                    throw new CleverReachException('oAuth failed', 1635148117);
                }

                //Cache the token for 30 days
                $this->cache->set($cacheIdentifier, $result['access_token'], [], $result['expires_in']);
                return $result['access_token'];
            }
        } catch (CleverReachException $e) {
            throw new AuthenticationFailedException(
                'CleverReach authentication failed. Credentials correct?',
                1485944436
            );
        }
    }


    /**
     * General method to fire API-Requests
     *
     * @param string $method HTTP method (GET/POST/PUT...)
     * @param string $resource REST-Resource
     * @param array|null $arguments arguments for the request
     * @return mixed decoded response
     * @throws ApiRequestException
     * @throws NotFoundException|GuzzleException
     */
    private function fireRequest($method, $resource, array $arguments = null)
    {
        //Build uri and set GET-Arguments
        $uri = new Uri($this->settings['apiEndpoint'] . '/' . $resource);

        return $this->callUri($method, $uri, $arguments);
    }


    /**
     * Extract a human-readable message from a decoded error response.
     *
     * The API does not always use the same shape: "error" may be a plain
     * string (e.g. for invalid credentials) or an array with a "message"
     * key. Accessing ['error']['message'] unconditionally throws a
     * TypeError when "error" is a string (see issue #18).
     *
     * @param mixed $decodedResponse result of json_decode(..., true)
     */
    public static function extractErrorMessage($decodedResponse): string
    {
        if (!is_array($decodedResponse) || !isset($decodedResponse['error'])) {
            return 'No error message given';
        }

        $error = $decodedResponse['error'];
        if (is_string($error) && $error !== '') {
            return $error;
        }
        if (is_array($error) && isset($error['message']) && is_string($error['message']) && $error['message'] !== '') {
            return $error['message'];
        }

        return 'No error message given';
    }

    /**
     * General method to fire API-Requests
     *
     * @param string $method HTTP method (GET/POST/PUT...)
     * @param Uri $uri URI resource
     * @param array|null $arguments arguments for the request
     * @return mixed decoded response
     * @throws ApiRequestException
     * @throws NotFoundException|GuzzleException
     */
    private function callUri($method, Uri $uri, array $arguments = null)
    {
        //Build uri and set GET-Arguments
        if ($method === 'GET' && $arguments !== null) {
            $uri = $uri->withQuery(http_build_query($arguments));
        }

        $request = new Request(
            $method,
            $uri,
            [
                'Content-Type' => 'application/json; charset=utf-8',
                'Authorization' => 'Bearer ' . $this->apiToken
            ],
            $method !== 'GET' && $arguments !== null ? json_encode($arguments) : null
        );

        //Fire request and get response-body
        $client = new Client();
        $response = $client->send($request, ['http_errors' => false]);
        $decodedResponse = json_decode($response->getBody()->getContents(), true);

        //Success? Return data
        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            return $decodedResponse;
        }

        $errorMessage = self::extractErrorMessage($decodedResponse);


        if ($response->getStatusCode() === 404) {
            throw new NotFoundException($errorMessage, 1485941450);
        }

        throw new ApiRequestException($errorMessage, 1485941456);

    }
}
