<?php

/**
 * Server Executor Class File
 *
 * Contains the ServerExector class that performs all the tasks for the main Server
 *
 * @author Robbie Hott
 * @license https://opensource.org/licenses/BSD-3-Clause BSD 3-Clause
 * @copyright 2016 the Rector and Visitors of the University of Virginia, and
 *            the Regents of the University of California
 */
namespace snac\server;

use League\OAuth2\Client\Token\AccessToken;
use snac\server\database\DBUtil;
/**
 * Server Executor Class
 *
 *  Contains functions that the Server's workflow engine needs to complete its work.
 *
 * @author Robbie Hott
 */
class ServerExecutor {

    /**
     * @var \snac\server\database\DBUtil Constellation Storage Object
     */
    private $cStore = null;

    /**
     * @var \snac\server\database\DBUser User Storage Object
     */
    private $uStore = null;

    /**
     * @var \snac\server\elastic\ElasticSearchUtil Elastic Search Utility class
     */
    private $elasticSearch = null;

    /**
     * @var \snac\server\neo4j\Neo4JUtil Neo4J Utility class
     */
    private $neo4J = null;

    /**
     * @var \snac\server\mailer\Mailer Email Utility class
     */
    private $mailer = null;

    /**
     * @var \snac\data\User Current user object
     */
    private $user = null;

    /**
     * @var boolean[] List of permission for the current user, as associative array keys
     */
    private $permissions = null;

    private $authType = null;

    /**
     * @var \Monolog\Logger $logger the logger for this server
     */
    private $logger;

    /**
     * Constructor
     *
     * @param string[] $user The user array from the Server's input
     */
    public function __construct($user = null, $apikey = null) {
        global $log;

        // create a log channel
        $this->logger = new \Monolog\Logger('ServerExec');
        $this->logger->pushHandler($log);

        $this->cStore = new \snac\server\database\DBUtil();
        $this->uStore = new \snac\server\database\DBUser();
        $this->elasticSearch = new \snac\server\elastic\ElasticSearchUtil();
        $this->neo4J = new \snac\server\neo4j\Neo4JUtil();
        $this->mailer = new \snac\server\mailer\Mailer();
        $this->logger->debug("Starting ServerExecutor");

        $this->permissions = array();
        /***************************************
         * USER AUTHENTICATION PROCESS
         ***************************************
         *
         * If the $user associative array is set, we'll assume the user is authenticating with the OAuth2
         * login information.  This is likely the WebUI or web-authenticated users.  Here, we will use
         * authenticateUser, which checks the $user object for id, username, or email to attempt a login.
         *
         *      Tom's Aside: The expectation is that userID or userName
         *      will have valid values. If not then the user probably
         *      lost their userid, so just pull back the first user with
         *      the email address in getEmail(). There is
         *      also the expectation that the case of missing
         *      both userID and userName is very rare.
         *
         * If the $user associative array is NOT set, but we have an API key, we will attempt to
         * find the user associated with the API key and instantiate that user object.  The call
         * to authenticateUserByAPIKey will lookup and verify the API key, then return the correct
         * user object from the database.  Since the user will not have an OAuth2 session, we will
         * then generate a temporary session to use.
         */
        if ($user != null) {
            // authenticate user here!
            $this->logger->debug("Authenticating User");
            $userObj = new \snac\data\User($user);
            // authenticateUser sets $this->user
            if (!$this->authenticateUser($userObj)) {
                throw new \snac\exceptions\SNACUserException("User is not authorized", 403);
            }
            $this->logger->debug("User authenticated successfully");

            $this->getUserPermissions();

            $this->authType = "user";
        } else if ($user == null && $apikey != null) {
            // authenticate and get user
            $userObj = $this->uStore->authenticateUserByAPIKey($apikey);
            // create a temporary session
            $userObj->generateTemporarySession();

            // authenticateUser sets $this->user
            if (!$this->authenticateUser($userObj)) {
                throw new \snac\exceptions\SNACUserException("User is not authorized", 403);
            }
            $this->logger->debug("User authenticated successfully");

            $this->getUserPermissions();
            $this->authType = "apikey";
        }

    }

    public function isAPIKeyAuth() {
        return $this->authType == "apikey";
    }

    public function isUserAuth() {
        return $this->authType == "user";
    }

    /**
     * Check OAuth Authentication
     *
     * Checks the User against OAuth and validates their token.
     *
     * @param \snac\data\User $user The user to validate
     * @return boolean true on success, false on failure
     */
    private function checkOAuth($user) {
        // Google OAuth Settings (from Config)
        $clientId     = \snac\Config::$OAUTH_CONNECTION["google"]["client_id"];
        $clientSecret = \snac\Config::$OAUTH_CONNECTION["google"]["client_secret"];
        // Change this if you are not using the built-in PHP server
        $redirectUri  = \snac\Config::$OAUTH_CONNECTION["google"]["redirect_uri"];
        // Initialize the provider
        $provider = new \League\OAuth2\Client\Provider\Google(compact('clientId', 'clientSecret', 'redirectUri'));

        try {
            $this->logger->debug("Trying to connect to OAuth2 Server to get user details");

            $accessToken = new AccessToken($user->getToken());

            $ownerDetails = $provider->getResourceOwner($accessToken);

            if (strtolower($ownerDetails->getEmail()) != strtolower($user->getEmail())) {
                // This user's token doesn't match the user's email
                $this->logger->debug("Email mismatch from the user and OAuth details");
                return false;
            }
            $this->logger->debug("Successfully got user details from OAuth2 Server");
        } catch (\Exception $e) {
            $this->logger->debug("Could not get user details from OAuth2 Server: ".$e->getMessage());
            return false;
        }

        // Could connect using the token, emails matched, so all's good
        return true;
    }

    /**
     * Check if the current user has permission
     *
     * Checks whether the current user has the permission requested.  If the permissions have not been set up
     * in this server executor instance yet, it will automatically create it from the user object.
     *
     * @param  string  $permission The permission/privilege name
     * @return boolean             True if the user has that permission, false otherwise
     */
    function hasPermission($permission) {
        if ($this->permissions == null) {
            $this->getUserPermissions();
        }

        if (isset($this->permissions[$permission]) && $this->permissions[$permission] === true)
            return true;

        return false;
    }

    /**
     * Get User Permissions
     *
     * Gets the associative array of permissions for the current user. If the user is not set, then there are
     * available permissions and it will return an empty array.  The permission list is also set in the private
     * field of this class.
     *
     * @return boolean[] Associative array of permissions
     */
    function getUserPermissions() {
        $this->permissions = array();
        if ($this->user != null) {
            $user = $this->uStore->readUser($this->user);
            foreach ($user->getRoleList() as $role) {
                foreach ($role->getPrivilegeList() as $privilege) {
                    $this->permissions[$privilege->getLabel()] = true;
                }
            }
        }
        return $this->permissions;
    }

    /**
     * Authenticate User
     *
     * Authenticates the user by checking the user store (dbuser)
     *
     * @param \snac\data\User $user User information to check
     * @return boolean true if user authenticated, false if not
     */
    public function authenticateUser($user) {
        $this->logger->debug("Starting Authentication function");
        if ($user != null) {
            $this->logger->debug("Attempting to authenticate user", $user->toArray());

            // If the user exists in our database and we know about this token,
            // then we'll let them continue. Else, we will try to authenticate
            // with Google, check their information, and add them to the database.

            // Check that the user has a session in the database
            //$this->user = $this->uStore->checkSessionActive($user);
            $this->user = false;

            if ($user->getUserName() != null) {
                // For purposes of authentication, the UserName is required

                $this->user = $this->uStore->readUser($user);
                $this->logger->debug("Read user", array($this->user));

                if ($this->user === false) {
                    // The user wasn't found in the database
                    throw new \snac\exceptions\SNACUserException("Invalid OAuth user", 403);
                }
            } else {
                throw new \snac\exceptions\SNACUserException("Username required for login", 400);
            }

            $this->logger->debug("The user was found in the database", $this->user->toArray());
            $this->user->setToken($user->getToken());

            // Use the values passed in from the client to update the user object,
            // if applicable
            $this->user->setAvatar($user->getAvatar());
            $this->user->setAvatarSmall($user->getAvatarSmall());
            $this->user->setAvatarLarge($user->getAvatarLarge());
            if ($this->user->getFirstName() == null)
                $this->user->setFirstName($user->getFirstName());
            if ($this->user->getLastName() == null)
                $this->user->setLastName($user->getLastName());
            if ($this->user->getFullName() == null)
                $this->user->setFullName($user->getFullName());
            if ($this->user->getEmail() == null)
                $this->user->setEmail($user->getEmail());
            $this->uStore->saveUser($this->user);
            $this->logger->debug("Updated the user with their token", $this->user->toArray());

            if ($this->user !== false && $this->uStore->sessionExists($this->user)) {
                if ($this->uStore->sessionActive($this->user)) {
                    // The session is still active
                    $this->logger->debug("User is valid from SNAC details");
                    return true;
                } else {
                    // The session has expired, so we will be nice and extend
                    $this->logger->debug("User is valid from SNAC details");
                    return $this->uStore->sessionExtend($this->user);
                }

            } else if ($this->user !== false && $this->user->getToken() != null) {
                // Remove all old sessions for this user
                $this->uStore->clearAllSessions($this->user);

                // Try to add the session (check google first)
                if (isset($this->user->getToken()["authority"]) &&
                    $this->user->getToken()["authority"] == "snac") {
                    // This was a fake but legit token from SNAC
                    return true;
                } else if ($this->checkOAuth($this->user) &&
                    $this->uStore->addSession($this->user)) {
                    // Google approved the session and we successfully added it
                    return true;
                } else {
                    throw new \snac\exceptions\SNACUserException("User did not have a valid session to capture", 400);
                }
            } else {
                throw new \snac\exceptions\SNACUserException("User did not have session", 400);
            }

            $this->logger->debug("Something went wrong checking user in SNAC");
            return false;
        }


        // If the user is null, then we're okay on authentication (no permissions)
        $this->logger->debug("User object was null: no permissions but okay auth");
        return true;
    }

    /**
     * Start the user session
     *
     * Starts the user session (authenticates the user, if needed), and fills out the response
     * with a sucess or failure based on whether or not the user was successfully authenticated, as
     * well as the user information (snac ID) which may be useful to the web ui and other clients
     *
     * @return string[] The response to send to the client
     */
    public function startSession() {
        $response = array();

        $this->authenticateUser($this->user);

        if ($this->user != null) {
            $response["user"] = $this->user->toArray();
            $response["result"] = "success";
        } else {
            $response["result"] = "failure";
        }

        return $response;
    }


    /**
     * Update the User Information
     *
     * Calls saveUser to save the user information to the database.  Then returns the user object.
     *
     * @param string[]|null $input The input from the client
     * @return string[] The response to send to the client
     */
    public function updateUserInformation(&$input) {
        $response = array();

        $updated = new \snac\data\User($input["user_update"]);

        $success = false;
        if ($this->user->getUserName() == $updated->getUserName()) {
            $this->user->setFirstName($updated->getFirstName());
            $this->user->setLastName($updated->getLastName());
            $this->user->setFullName($updated->getFullName());
            $this->user->setEmail($updated->getEmail());
            $this->user->setWorkEmail($updated->getWorkEmail());
            $this->user->setWorkPhone($updated->getWorkPhone());
            $success = $this->uStore->saveUser($this->user);
            if ($success === true)
                $response["user_update"] = $this->user->toArray();
        } else {
            if ($this->uStore->readUser($updated) !== false) {
                $success = $this->uStore->saveUser($updated, true);
                if ($success === false) {
                    $response["error"] = "Could not save the user";
                }
            } else {
                $updated = $this->uStore->createUser($updated, true);
                if ($updated !== false)
                    $success = true;
                else
                    $response["error"] = "Could not create the user";
            }

            // If the user was successfully created or saved, then modify their groups and return the full user object
            if ($success === true) {
                $retUser = $this->uStore->readUser($updated);

                // If we have groups to modify, then update them appropriately.   To remove all groups, the parameter
                // must be sent as an empty array
                if (isset($input["groups_update"]) && is_array($input["groups_update"])) {
                    $currentGroups = $this->uStore->listGroupsForUser($retUser);

                    foreach ($currentGroups as $current) {
                        $this->uStore->removeUserFromGroup($retUser, $current);
                    }

                    foreach ($input["groups_update"] as $newGroup) {
                        $this->uStore->addUserToGroup($retUser, new \snac\data\Group($newGroup));
                    }
                }
                $response["user_update"] = $retUser->toArray();

            }
        }

        if ($success === true) {
            $response["result"] = "success";
        } else {
            $response["result"] = "failure";
        }

        return $response;
    }

    /**
     * Search the Users
     *
     * Searches the current users of the system based on the query from the input.  Returns a list
     * of those matching users.
     *
     * @param string[] $input The input from the client
     * @return string[] The response to send to the client
     */
    public function searchUsers(&$input) {
        if (!isset($input["query_string"]))
            throw new \snac\exceptions\SNACInputException("Query string required to search", 400);

        $getAll = true;
        if (isset($input["filter"])) {
            if ($input["filter"] == "active")
                $getAll = false;
        }
        $roleFilter = null;
        if (isset($input["role"])) {
            $roleFilter = $input["role"];
        }

        $count = \snac\Config::$SQL_LIMIT;
        if (isset($input["count"]))
            $count = $input["count"];

        $results = $this->uStore->searchUsers(
                        $input["query_string"],
                        $count,
                        $roleFilter,
                        $getAll);


        $response = array();
        $response["results"] = array();
        foreach ($results as $result) {
            array_push($response["results"], $result->toArray(false));
        }

        return $response;
    }

    /**
     * List Users
     *
     * Calls through to DBUser to ask for the list of users
     *
     * @param  string[] $input Input array from the client
     * @return string[]        Response to send to the client including the list of Users
     */
    public function listUsers(&$input) {

        $getAll = true;
        if (isset($input["filter"])) {
            if ($input["filter"] == "active")
                $getAll = false;
        }

        $allUsers = $this->uStore->listUsers($getAll);

        $response = array();
        if (count($allUsers) > 0) {
            $response["users"] = array();
            foreach ($allUsers as $user) {
                array_push($response["users"], $user->toArray());
            }
            usort($response["users"], function($a, $b) {

                if (!isset($a["fullName"]) && isset($b["fullName"]))
                    return 1;
                else if (isset($a["fullName"]) && !isset($b["fullName"]))
                    return -1;
                else if (!isset($a["fullName"]) && !isset($b["fullName"]))
                    return 0;
                // default sort by name
                return $a["fullName"] <=> $b["fullName"];
            });
            $response["result"] = "success";
        } else {
            $response["result"] = "failure";
        }
        return $response;
    }

    /**
     * List Groups
     *
     * Calls through to DBUser to ask for the list of groups
     *
     * @param  string[] $input Input array from the client
     * @return string[]        Response to send to the client including the list of Users
     */
    public function listGroups(&$input) {

        $allGroups = $this->uStore->listGroups();
        $response = array();
        if ($allGroups !== false) {
            $response["groups"] = array();
            foreach ($allGroups as $group) {
                array_push($response["groups"], $group->toArray());
            }
            $response["result"] = "success";
        } else {
            $response["result"] = "failure";
        }
        return $response;
    }


    /**
     * End user session
     *
     * This ends the current user's session by using DBUser's removeSession method.
     *
     * @return string[] The response to send to the client
     */
    public function endSession() {
        $response = array();
        if ($this->user != null) {
            $this->logger->debug("Ending Session for user", $this->user->toArray());
            $this->uStore->removeSession($this->user);
            $response["user"] = $this->user->toArray();
            $response["result"] = "success";
        } else {
            $response["result"] = "failure";
        }
        $this->logger->debug("User Session ended");

        return $response;
    }

    /**
     * Read Vocabulary
     *
     * Reads the vocabulary from the database, based on the input given and returns
     * the result
     *
     * @param string[] $input Direct server input
     * @return string[] The response to send to the client
     */
    public function readVocabulary(&$input) {
        $response = array();
        $term = null;
        if (isset($input["term_id"])) {
            if (isset($input["type"]) && $input["type"] == "geoPlace") {
                $term = $this->cStore->buildGeoTerm($input["term_id"]);
            } else {
                $term = $this->cStore->populateTerm($input["term_id"]);
            }
        } elseif (isset($input["term_value"]) && isset($input["type"])) {
            $term = $this->cStore->populateTerm(null, $input["term_value"], $input["type"]);
        } elseif (isset($input["uri"])) {
            $term = $this->cStore->populateTerm(null, null, null, $input["uri"]);
        }


        if ($term !== null) {
            $response["term"] = $term->toArray();
            $response["result"] = "success";
        } else {
            $response["term"] = null;
            $response["result"] = "failure";
        }

        return $response;
    }


    /**
     * Search Vocabulary
     *
     * Searches the vocabulary from the database, based on the input given and returns
     * a list of results
     *
     * @param string[] $input Direct server input
     * @return string[] The response to send to the client
     */
    public function searchVocabulary(&$input) {
        $response = array();
        if (isset($input["term_id"])) {
            return $this->readVocabulary($input);
        } else {
            if (!array_key_exists("type", $input) || !array_key_exists("query_string", $input)) {
                throw new \snac\exceptions\SNACInputException("Missing required field.", 400);
            }

            // Create data structure for information to search
            $search = [
                "type" => $input["type"],
                "query_string" => $input["query_string"],
                "entity_type" => isset($input["entity_type"]) ? $input["entity_type"] : null,
                "count" => isset($input["count"]) ? $input["count"] : 100
            ];

            switch ($search["type"]) {
                case "holding":
                    $response["results"] = array();
                    $response["results"] = $this->neo4J->searchHoldingInstitutions($search["query_string"], $search["count"]);
                    break;
                default:
                    $response["results"] = array();
                    $results = $this->cStore->searchVocabulary(
                        $search["type"],
                        $search["query_string"],
                        $search["entity_type"],
                        $search["count"]);
                    foreach ($results as $result)
                        array_push($response["results"], $result->toArray(false));
                    break;
            }
        }

        return $response;
    }


    /**
     * Update the Controlled Vocabulary
     *
     * Calls saveUser to save the user information to the database.  Then returns the user object.
     *
     * @param string[]|null $input The input from the client
     * @return string[] The response to send to the client
     */
    public function updateVocabulary(&$input) {
        $response = array();
        $success = false;
        $term = null;

        if (isset($input["type"]) && $input["type"] == "geo_term") {
            $term = new \snac\data\GeoTerm($input["term"]);
        } else {
            $term = new \snac\data\Term($input["term"]);
        }

        if ($term->getID() == null || $term->getID() == "") {
            // We are doing an insert
            $writtenTerm = null;
            if (isset($input["type"]) && $input["type"] == "geo_term") {
                $writtenTerm = $this->cStore->writeGeoTerm($term);
            } else {
                $writtenTerm = $this->cStore->writeVocabularyTerm($term);
            }

            if ($writtenTerm) {
                $success = true;
                $response["term"] = $writtenTerm->toArray();
            } else {
                $response["error"] = "Term could not be written";
            }
        } else {
            // Get the one out of the database
            $current = null;
            if (isset($input["type"]) && $input["type"] == "geo_term") {
                $current = $this->cStore->buildGeoTerm($term->getID());
            } else {
                $current = $this->cStore->populateTerm($term->getID());
            }

            if ($current->getType() == $term->getType() && $term->getTerm() != null && $term->getTerm() != "") {
                // The term didn't change type and does not have an empty term field, so update
                throw new \snac\exceptions\SNACPermissionException("Currently the system is not allowing updating terms.", 403);
            }
            $response["error"] = "The term to update was not found in the database.";
        }

        if ($success === true) {
            $response["result"] = "success";
        } else {
            $response["result"] = "failure";
        }

        return $response;
    }

    /**
     * Search Resources
     *
     * Searches the resources from the database, based on the input given and returns
     * a list of results
     *
     * @param string[] $input Direct server input
     * @return string[] The response to send to the client
     */
    public function searchResources(&$input) {
        $response = array();
        $start = $input["start"] ?? null;
        $count = $input["count"] ?? null;
        $filters = $input["filters"] ?? null;

        if (isset($input["term"])) {
            $response = $this->elasticSearch->searchResourceIndex($input["term"], $start, $count, $filters);
            // If there are results from the search, then replace them with full
            // resources from the database (rather than from ES results)
            $this->logger->debug("Got the following ES result", $response);
            if (isset($response["results"])) {
                $results = $response["results"];
                $response["results"] = array();
                foreach ($results as $result) {
                    $resource = $this->cStore->readResource($result["id"]);
                    if (isset($resource)) {
                        $response["results"][] = $resource->toArray();
                    }
                }
            }
        }

        $this->logger->debug("Returning the following resource search results", $response);
        return $response;
    }

    /**
     * Read Resource
     *
     * Given a resource id in the input, returns the resource object in the
     * response to the user.  If there is an error, it will add that.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACInputException
     * @return string[] The response to send to the client
     */
    public function readResource(&$input) {
        $response = [];
        $resource = null;

        try {
            if (!isset($input["resourceid"])) {
                throw new \snac\exceptions\SNACInputException("No resource to read", 400);
            }
            $id = $input["resourceid"];
            $version = null;
            if (isset($input["version"]))
                $version = $input["version"];
            $resource = $this->cStore->readResource($id, $version);

            if (isset($resource))
                $response["resource"] = $resource->toArray();
            $response["related_constellations"] = [];

            if (isset($input["relationships"])) {
                $icids = $this->neo4J->getResourcesRelatedConstellationIDs($input["resourceid"]);
                foreach ($icids as $icid) {
                    $constellation = $this->cStore->readPublishedConstellationByID($icid, \snac\server\database\DBUtil::$READ_SHORT_SUMMARY);
                    if (isset($constellation) && $constellation != false) {
                        $response["related_constellations"][] = $constellation->toArray();
                    }
                }
            }
            $this->logger->debug("Serialized resource for output to client", $response);
        } catch (Exception $e) {
            $response["error"] = $e;
        }
        return $response;
    }

    /**
     * List the SNAC roles
     *
     * List all the roles in SNAC.
     *
     * @return \snac\data\Role[] List of Roles
     */
    public function listRoles() {
        $roleList = array();
        foreach ($this->uStore->listRoles() as $role) {
            array_push($roleList, $role->toArray());
        }
        $response = array (
            "result" => "success",
            "roles" =>  $roleList
        );
        return $response;
    }

    /**
     * List the SNAC institutions
     *
     * Gets a list of constellations that are institutions in SNAC (those that individual users could be
     * affiliated with).
     *
     * @return \snac\data\Constellation[] List of Institutional Constellations
     */
    public function listInstitutions() {

        $constellationList = array();
        foreach ($this->uStore->listInstitutions() as $constellation) {
            array_push($constellationList, $constellation->toArray());
        }
        $response = array (
            "result" => "success",
            "constellation" =>  $constellationList
        );
        return $response;
    }

    /**
     * List User Messages
     *
     * Returns a list of messages sent to a given user.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function userMessages($input = null) {
        /*
         * Get the list of Messages for the user
         */
        $response["messages"] = array();
        $messages = $this->uStore->listMessagesToUser($this->user, false);
        foreach ($messages as $message) {
            array_push($response["messages"], $message->toArray());
        }
        $response["result"] = "success";
        return $response;
    }

    /**
     * List Archived Messages
     *
     * Returns a list of a user's archived messages.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function listUserArchivedMessages($input = null) {
        $response["messages"] = array();
        $messages = $this->uStore->listMessagesToUser($this->user, false, false, true);
        foreach ($messages as $message) {
            array_push($response["messages"], $message->toArray());
        }
        $response["result"] = "success";
        return $response;
    }

    /**
     * List Sent Messages
     *
     * Returns a list of a user's sent messages.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function listUserSentMessages($input = null) {
        $response["messages"] = array();
        $messages = $this->uStore->listMessagesFromUser($this->user);
        foreach ($messages as $message) {
            array_push($response["messages"], $message->toArray());
        }
        $response["result"] = "success";
        return $response;
    }

    /**
     * Create New SNAC institution
     *
     * Takes an existing SNAC constellation id and inserts it as an affiliated institution in SNAC.
     *
     * @param string[] $input Input array with constellationid key.
     * @return string[] The response to send to the client
     */
    public function createInstitution($input) {
        // Try to read the constellation
        $response = [
            "result" => "failure"
        ];
        $constellation = $this->cStore->readPublishedConstellationByID($input["constellationid"], \snac\server\database\DBUtil::$READ_MICRO_SUMMARY);

        if ($constellation) {
            $inserted = $this->uStore->writeInstitution($constellation);

            if ($inserted) {
                $response = [
                    "result" => "success",
                    "constellation" =>  $constellation->toArray()
                ];
            } else {
                $response["error"] = "Could not write Institution";
            }
        } else {
            $response["error"] = "No Constellation found";
        }
        return $response;
    }

    /**
     * Archive Message
     *
     * Archives the message with given message id if it exists and the user has
     * permission to archive this message (sender or recipient).  Note, this method
     * only sets the delete flag; a message is never actually deleted.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACInputException
     * @throws \snac\exceptions\SNACPermissionException
     * @return string[] The response to send to the client
     */
    public function archiveMessage(&$input) {
        if (!isset($input["messageid"])) {
            throw new \snac\exceptions\SNACInputException("No message ID given to archive", 400);
        }
        $response = array();

        $message = $this->uStore->getMessageByID($input["messageid"]);

        if ($message === false) {
            throw new \snac\exceptions\SNACInputException("Message does not exist", 404);
        }
        $this->logger->debug("Archiving message", $message->toArray());

        if (($message->getToUser() !== null && $message->getToUser()->getUserID() === $this->user->getUserID()) ||
            ($message->getFromUser() !== null && $message->getFromUser()->getUserID() === $this->user->getUserID())) {
                $response["message"] = $message->toArray();
        } else {
            throw new \snac\exceptions\SNACPermissionException("User does not have permission to archive the message.", 403);
        }

        $this->logger->debug("Starting to archive");
        $success = $this->uStore->archiveMessage($message);
        $this->logger->debug("Done archiving");
        if ($success)
            $response["result"] = "success";
        else
            $response["result"] = "failure";

        $this->logger->debug("Archived", $response);
        return $response;

    }

    /**
     * Read Message
     *
     * Given a message id on input, read the message and return it to the client, if they
     * have permissions to read it.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACInputException
     * @throws \snac\exceptions\SNACPermissionException
     * @return string[] The response to send to the client
     */
    public function readMessage(&$input) {
        if (!isset($input["messageid"])) {
            throw new \snac\exceptions\SNACInputException("No message ID given to read", 400);
        }
        $response = array();

        $message = $this->uStore->getMessageByID($input["messageid"]);

        if ($message === false) {
            throw new \snac\exceptions\SNACInputException("Message does not exist", 404);
        }

        if (($message->getToUser() !== null && $message->getToUser()->getUserID() === $this->user->getUserID()) ||
            ($message->getFromUser() !== null && $message->getFromUser()->getUserID() === $this->user->getUserID())) {
                $response["message"] = $message->toArray();
        } else {
            throw new \snac\exceptions\SNACPermissionException("User does not have permission to read the message.", 403);
        }

        $response["result"] = "success";
        return $response;

    }

    /**
     * Send Message
     *
     * Sends a message given on input to a user, then emails them to notify them
     * of the message.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACInputException
     * @return string[] The response to send to the client
     */
    public function sendMessage(&$input) {
        if (!isset($input["message"])) {
            throw new \snac\exceptions\SNACInputException("No message given to send", 400);
        }
        $response = array();

        $message = new \snac\data\Message($input["message"]);

        if ($message->getFromUser() === null || $message->getFromUser()->getUserID() !== $this->user->getUserID()) {
            throw new \snac\exceptions\SNACPermissionException("User does not have permission to send messages as another user.", 403);
        }
        $toUser = $this->uStore->readUser($message->getToUser());
        if ($toUser === false) {
            throw new \snac\exceptions\SNACUserException("Recipient User does not exist.", 400);
        }

        $message->setToUser($toUser);

        // Send the message
        $this->uStore->writeMessage($message);

        // Email the message, if needed
        $this->mailer->sendUserMessage($message);

        $response["result"] = "success";
        return $response;
    }


    /**
     * Send Feedback
     *
     * Sends the given message as feedback to the correct user to handle feedback. It also
     * emails the user to notify them of the feedback.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACInputException
     * @return string[] The response to send to the client
     */
    public function sendFeedback(&$input) {
        if (!isset($input["message"])) {
            throw new \snac\exceptions\SNACInputException("No feedback message given to send", 400);
        }
        $response = array("result" => "failure");

        $message = new \snac\data\Message($input["message"]);
        $this->logger->debug("Message received", $message->toArray());

        if ($message->getFromUser() === null && $message->getFromString() === null) {
            throw new \snac\exceptions\SNACPermissionException("Feedback can't be sent completely anonymously.", 403);
        } else if ($message->getFromUser() !== null && $this->user !== null && $message->getFromUser()->getUserID() !== $this->user->getUserID()) {
            throw new \snac\exceptions\SNACPermissionException("User does not have permission to send feedback as another user.", 403);
        } else if ($message->getFromUser() === null && $this->user !== null) {
            throw new \snac\exceptions\SNACPermissionException("Feedback can't be anonymous if the user is logged in.", 403);
        } else if ($message->getFromUser() !== null && $this->user === null) {
            throw new \snac\exceptions\SNACPermissionException("Feedback can't be sent from a user if they are not logged in.", 403);
        }


        if (isset(\snac\Config::$FEEDBACK_OSTICKET_ONLY) && \snac\Config::$FEEDBACK_OSTICKET_ONLY) {
            // Only send to OS Ticket
            $osticket = new \snac\server\support\OSTicket();
            $osticket->submitMessageAsTicket($message);
            $response["result"] = "success";

        } else if (isset(\snac\Config::$FEEDBACK_RECIPIENTS) && is_array(\snac\Config::$FEEDBACK_RECIPIENTS)) {
            foreach (\snac\Config::$FEEDBACK_RECIPIENTS as $recipient) {
                $tmpUser = new \snac\data\User();
                $tmpUser->setUserName($recipient);
                $tmpUser->setEmail($recipient);
                $tmpUser->setFullName($recipient);
                if (!\snac\Config::$FEEDBACK_EMAIL_ONLY) {
                    $toUser = $this->uStore->readUser($tmpUser);
                    if ($toUser === false) {
                        throw new \snac\exceptions\SNACUserException("Recipient User does not exist.", 400);
                    }
                    $message->setToUser($toUser);

                    // Send the message through the system
                    $this->uStore->writeMessage($message);
                } else {
                    $message->setToUser($tmpUser);
                }

                // Send the message via email
                $this->mailer->sendUserMessage($message);

            }
            $response["result"] = "success";
        }
        return $response;
    }

    /**
     * Institutional Information
     *
     * Given a constellationid as input or a user object's affiliation, this method
     * will look up institutional information, including the summary constellation,
     * the editing stats, and the connectivity of that institution as a holding
     * repository in SNAC.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACInputException
     * @return string[] The response to send to the client
     */
    public function institutionInformation(&$input) {
        $icid = null;
        if (isset($input["constellationid"]) && $this->hasPermission("Modify Users")) {
            $icid = $input["constellationid"];
        } else {
            if ($this->user == null || $this->user->getAffiliation() == null) {
                $response["result"] = "failure";
                $response["error"] = "The user does not exist.";
                return $response;
            }
            $icid = $this->user->getAffiliation()->getID();
        }

        if ($icid == null) {
            $response["result"] = "failure";
            $response["error"] = "The institution does not exist.";
            return $response;
        }

        // Reading the published version will look up the correct Constellation through the Lookup table, in case the
        // affiliation has been merged
        $affil = $this->cStore->readPublishedConstellationByID($icid, \snac\server\database\DBUtil::$READ_SHORT_SUMMARY);

        $this->logger->debug("Getting stats from postgres");
        $stats = $this->cStore->getInstitutionReportData($affil);
        $this->logger->debug("Done with postgres, getting stats from neo4j");
        $counts = $this->neo4J->getHoldingInstitutionStats($affil);
        $this->logger->debug("Done with neo4j stats");
        $response = [
            "result" => "success",
            "constellation" => $affil->toArray(),
            "stats" => $stats,
            "counts" => $counts
        ];
        return $response;
    }

    /**
     * Generate User API Key
     *
     * Uses the APIKeyGenerator to generate a new API key and stores it in the database.
     * The process of storing creates an expiration time (currently 1 year after the
     * generation time).  The first 8 characters of the key are left un-encrypted as a lable
     * to refer to the key for the user.
     *
     * @throws \snac\exceptions\SNACDatabaseException
     * @return string[] The response to send to the client
     */
    public function generateUserAPIKey() {
        // can only generate an API key for logged-in users
        if ($this->user != null && $this->user !== false) {
            $key = $this->uStore->generateUserAPIKey($this->user);

            if ($key == null) {
                //error
                throw new \snac\exceptions\SNACDatabaseException("User API key could not be generated.");
            }

            $response = [
                "result" => "success",
                "key" => $key->toArray()
            ];
            return $response;
        }
    }

    /**
     * Revoke API Key
     *
     * Given the label of an API key, if that key belongs to this user, then this method will
     * request DBUser to remove the key from the database (revoke it).
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACInputException
     * @return string[] The response to send to the client
     */
    public function revokeUserAPIKey($input) {
        $response = [
            "result" => "failure"
        ];
        // can only generate an API key for logged-in users
        if ($this->user != null && $this->user !== false && isset($input["apikey_label"])) {
            $success = $this->uStore->revokeUserAPIKey($this->user, $input["apikey_label"]);
            if ($success)
                $response["result"] = "success";
        }
        return $response;
    }


    /**
     * Get User Information
     *
     * Gets the user information, including their user information from the database as well
     * as the list of constellations they have in each stage of editing/review.  Creates and returns
     * an array of the user information to return to the client.
     *
     * @param string[]|null $input The input from the client
     * @return string[] The response to send to the client
     */
    public function userInformation($input = null) {
        $response = array();


        /*
         * Get the User object, if it exists
         */

        $user = null;
        $otherUser = false;
        if ($input == null) {
            $user = $this->user;
        } else {
            if (isset($input["user_edit"])) {
                $user = $this->uStore->readUser(new \snac\data\User($input["user_edit"]));
                $otherUser = true;
            }
        }

        if ($user == null) {
            $response["result"] = "failure";
            $response["error"] = "The user did not exist.";
            return $response;
        }
        $response["result"] = "success";

        // User Information array
        $info = [];

        $info["user"] = $user->toArray();

        /*
         * Get the list of Groups the User is a member of
         */
        $info["groups"] = array();
        $groups = $this->uStore->listGroupsForUser($user);
        foreach ($groups as $group) {
            array_push($info["groups"], $group->toArray());
        }

        /*
         * Get the list of Messages for the user
         */
        $info["messages"] = array();
        $messages = $this->uStore->listMessagesToUser($user, true, true);
        foreach ($messages as $message) {
            array_push($info["messages"], $message->toArray());
        }

        /*
         * Get the list of Constellations locked or checked out to the user
         *
         * "editing"      = checked out to the user for edit
         * "editing_lock" = currently locked from the user because they are editing
         */

        $this->logger->debug("Getting list of locked constellations to user");

        // First look for constellations editable
        $editList = $this->cStore->listConstellationsWithStatusForUser($user, "locked editing");

        $info["editing"] = array ();
        if ($editList !== false) {
            foreach ($editList as $constellation) {
                $item = array (
                        "id" => $constellation->getID(),
                        "version" => $constellation->getVersion(),
                        "nameEntry" => ($constellation->getPreferredNameEntry() ? $constellation->getPreferredNameEntry()->getOriginal() : null)
                );
                $this->logger->debug("User has checked out", $item);
                array_push($info["editing"], $item);
            }
        }

        // Give the editing list back in alphabetical order
        usort($info["editing"],
                function ($a, $b) {
                    return $a['nameEntry'] <=> $b['nameEntry'];
                });

        // Next look for currently editing constellations
        $editList = $this->cStore->listConstellationsWithStatusForUser($user, "currently editing");

        $info["editing_lock"] = array ();
        if ($editList !== false) {
            foreach ($editList as $constellation) {
                $item = array (
                        "id" => $constellation->getID(),
                        "version" => $constellation->getVersion(),
                        "nameEntry" => ($constellation->getPreferredNameEntry() ? $constellation->getPreferredNameEntry()->getOriginal() : null)
                );
                $this->logger->debug("User was currently editing", $item);
                array_push($info["editing_lock"], $item);
            }
        }

        // Give the editing list back in alphabetical order
        usort($info["editing_lock"],
            function ($a, $b) {
                return $a['nameEntry'] <=> $b['nameEntry'];
        });

        // Next look for sent for review constellations
        $editList = $this->cStore->listConstellationsWithStatusForUser($user, "needs review");

        $info["review_lock"] = array ();
        if ($editList !== false) {
            foreach ($editList as $constellation) {
                $item = array (
                        "id" => $constellation->getID(),
                        "version" => $constellation->getVersion(),
                        "nameEntry" => ($constellation->getPreferredNameEntry() ? $constellation->getPreferredNameEntry()->getOriginal() : null)
                );
                $this->logger->debug("User had for review", $item);
                array_push($info["review_lock"], $item);
            }
        }

        // Give the editing list back in alphabetical order
        usort($info["review_lock"],
            function ($a, $b) {
                return $a['nameEntry'] <=> $b['nameEntry'];
        });

        // Next look for needs review by this user constellations
        $editList = $this->cStore->listConstellationsWithStatusForUser($user, "needs review", null, null, true);

        $info["review"] = array ();
        if ($editList !== false) {
            foreach ($editList as $constellation) {
                $item = array (
                        "id" => $constellation->getID(),
                        "version" => $constellation->getVersion(),
                        "nameEntry" => ($constellation->getPreferredNameEntry() ? $constellation->getPreferredNameEntry()->getOriginal() : null)
                );
                $this->logger->debug("User needed to review", $item);
                array_push($info["review"], $item);
            }
        }

        // Give the editing list back in alphabetical order
        usort($info["review"],
            function ($a, $b) {
                return $a['nameEntry'] <=> $b['nameEntry'];
        });

        $editList = $this->cStore->listRecentConstellationsForUser($user, 10);
        $info["recent"] = array ();
        if ($editList !== false) {
            foreach ($editList as $constellation) {
                if ($constellation->getPreferredNameEntry() != null) {
                    $item = array (
                            "id" => $constellation->getID(),
                            "version" => $constellation->getVersion(),
                            "nameEntry" => ($constellation->getPreferredNameEntry() ? $constellation->getPreferredNameEntry()->getOriginal() : null)
                    );
                    array_push($info["recent"], $item);
                }
            }
        }


        // Check to see if we're editing a different user
        if ($otherUser) {
            $response["user_edit"] = $info;
        } else {
            $response = array_merge($response, $info);
        }

        return $response;
    }

    /**
     * Get Group Information
     *
     * Gets the group information, including the group information from the database as well
     * as the list of users in this group
     *
     * @param string[]|null $input The input from the client
     * @return string[] The response to send to the client
     */
    public function groupInformation($input = null) {
        $response = array();

        $group = null;
        if (isset($input["group"])) {
            $group = new \snac\data\Group($input["group"]);
            $group = $this->uStore->readGroup($group);
        } else {
            return array (
                "result" => "failure"
            );
        }
        $response["group"] = $group->toArray();

        $users = $this->uStore->listUsersInGroup($group);
        $response["users"] = array();
        foreach ($users as $user) {
            array_push($response["users"], $user->toArray());
        }

        $response["result"] = "success";
        return $response;
    }

    /**
     * Update Group Information
     *
     * Updates the group information passed in to the server
     *
     * @param  string[] $input Input from the client
     * @return string[] Response to the client
     */
    public function updateGroupInformation($input = null) {
        $response = array();

        $updated = new \snac\data\Group($input["group_update"]);

        $updated = $this->uStore->writeGroup($updated);

        $currentUsers = $this->uStore->listUsersInGroup($updated);

        foreach ($currentUsers as $current) {
            $this->uStore->removeUserFromGroup($current, $updated);
        }

        foreach ($input["users_update"] as $newUser) {
            $this->uStore->addUserToGroup(new \snac\data\User($newUser), $updated);
        }

        if ($updated === false) {
            $response["result"] = "failure";
            $response["error"] = "Could not save the group";
        } else {
            $response["result"] = "success";
            $response["group_update"] = $updated->toArray();
        }
        return $response;

    }

    /**
     * Write Constellation
     *
     * Uses DBUtil to write a constellation (from the input) in the database.  If no operation is set on the
     * Constellation, it returns a success as if it wrote, but without modifying the database.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACException
     * @return string[] The response to send to the client
     */
    public function writeConstellation(&$input) {
        $response = array();
        if (isset($input["constellation"])) {
            $constellation = new \snac\data\Constellation($input["constellation"]);
            $this->logger->debug("Writing Constellation Data", $input["constellation"]);
            $this->logger->debug("Writing Constellation toArray", $constellation->toArray());

            try {
                $validation = new \snac\server\validation\ValidationEngine();
                $hasOperationValidator = new \snac\server\validation\validators\HasOperationValidator();
                $validation->addValidator($hasOperationValidator);
                $validation->addValidator(new \snac\server\validation\validators\ResourceValidator());

                $success = $validation->validateConstellation($constellation);

            } catch (\snac\exceptions\SNACValidationException $e) {
                // If the Constellation has no changes, then don't do anything and allow the "update"
                // but don't do anything
                $response["constellation"] = $constellation->toArray();
                $response["result"] = "success";
                return $response;
            }


            try {
                if (isset($input["constellation"])) {

                    $result = null;

                    // Get the message, if the client supplied one
                    $saveLog = null;
                    if (isset($input["message"]) && $input["message"] != null && $input["message"] != "")
                        $saveLog = $input["message"];

                    // If the constellation has an ID, then we should check that it's actually checked-out to the user
                    // and the user is currently editing it!
                    if ($constellation->getID() != null) {
                        // Read the constellation summary and make sure the last version matches the current version
                        // if they match, write, else send failure back with note about updating old version

                        $this->logger->debug("Constellation had an ID, so we're doing an update", array($constellation->getID()));
                        $inList = false;
                        $cId = $constellation->getID();
                        $info = $this->cStore->readConstellationUserStatus($cId);
                        if (!is_array($info)) {
                            throw new \snac\exceptions\SNACInputException("Constellation does not have a current version", 404);
                        }
                        $status = $info["status"];
                        if ($info["userid"] === $this->user->getUserID() && $status === "currently editing") {
                            $inList = true;
                        }

                        if ($saveLog == null)
                            $saveLog = "Edits in Web UI";
                        if ($inList)
                            $result = $this->cStore->writeConstellation($this->user, $constellation, $saveLog);

                    // If the constellation does not currently have and ID, then we should write it and have it checked
                    // out to the user that wrote it.  Also, update the status to be currently editing
                    } else {
                        $this->logger->debug("Writing a new constellation");
                        if ($saveLog == null)
                            $saveLog = "New Constellation from Web UI";
                        $result = $this->cStore->writeConstellation($this->user, $constellation, $saveLog);
                        if ($result != null) {
                            $version = $this->cStore->writeConstellationStatus($this->user, $result->getID(),
                                    "currently editing", "New constellation is already in edit");
                            if ($version !== false)
                                $result->setVersion($version);
                        } else {
                            $this->logger->debug("Couldn't write the new constellation for some reason");
                            $response["result"] = "failure";
                            $response["error"] = "an unknown error occurred while trying to write";
                            return $response;
                        }
                    }

                    if (isset($result) && $result != null) {
                        $this->logger->debug("successfully wrote constellation");
                        $response["constellation"] = $result->toArray();
                        $response["result"] = "success";
                    } else {
                        $this->logger->debug("writeConstellation returned a null result or edits not allowed");
                        $response["result"] = "failure";
                        $response["error"] = "this version is not the current version, other edits have happened";
                    }
                }
            } catch (\Exception $e) {
                $this->logger->error("writeConstellation threw an exception");
                // Rethrow it, since we just wanted a log statement
                throw $e;
            }
        } else {
            $this->logger->debug("Constellation input value wasn't set to write");
            $response["result"] = "failure";
            $response["error"] = "no constellation to write";
        }
        return $response;
    }

    /**
     * Write Resource
     *
     * Writes the resource based on the input to the server.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACException
     * @return string[] The response to send to the client
     */
    public function writeResource(&$input) {
        $response = array();
        if (isset($input["resource"])) {
            $resource = new \snac\data\Resource($input["resource"]);

            if ($resource->getOperation() === \snac\data\AbstractData::$OPERATION_INSERT) {
                //check if resource is already in database, if so, return it
                $resourceCheck = $this->cStore->readResourceByData($resource);
                if ($resourceCheck !== false) {
                    $response['resource'] = $resourceCheck->toArray();
                    $response["result"] = "success-notice";
                    $response["message"] = [
                        "text" => "This resource already exists."
                    ];
                    return $response;
                }
            }

            try {
                // ensure resource id and version are strings for neo4j compatability.
                $resource->setID((string) $resource->getID());
                $resource->setVersion((string) $resource->getVersion());

                // Overwrite displayEntry on title updates
                $resource->setDisplayEntry($resource->getTitle());

                $result = $this->cStore->writeResource($this->user, $resource);
                if (isset($result) && $result != false) {
                    $this->elasticSearch->writeToResourceIndices($resource);
                    $this->neo4J->updateResourceIndex($resource);
                    $this->logger->debug("successfully wrote resource");
                    $response["resource"] = $result->toArray();
                    $response["result"] = "success";
                } else {
                    $this->logger->debug("writeResource returned a null result or edits not allowed");
                    $response["result"] = "failure";
                    $response["error"] = "could not write the resource";
                }
            } catch (\Exception $e) {
                $this->logger->error("writeResource threw an exception");
                // Rethrow it, since we just wanted a log statement
                throw $e;
            }

        } else {
            $this->logger->debug("Resource input value wasn't set to write");
            $response["result"] = "failure";
            $response["error"] = "no resource to write";
        }
        return $response;
    }

    /**
     * Merge ResourceS
     *
     * Transfer all resource relations from victim resource to target, and delete the victim resource.
     *
     * @param int $victimID Id of the resource to be deleted
     * @param int $targetID Id of the resource to be kept
     */
    public function mergeResources($victimID, $targetID) {
        $victim = $this->cStore->readResource($victimID);
        $target = $this->cStore->readResource($targetID);

        $this->neo4J->mergeResource($victim, $target);

        // Replace victim's id and version with target's in related_resource.
        $this->cStore->replaceResourceRelationResource($victim, $target);

        // Delete any resourceRelations that are now exact duplicates
        $this->cStore->deleteDuplicateResourceRelations($target);

        $this->deleteResource($victim);
    }

    /**
     * Delete Resource
     *
     * Delete Resource from ES, Neo4j and PSQL
     *
     * @param \snac\data\Resource
     */
    public function deleteResource($resource) {
        $this->elasticSearch->deleteFromResourceIndices($resource);
        $this->neo4J->deleteResource($resource);
        $this->cStore->deleteResource($resource, $this->user);
    }

    /**
     * Cascade Delete Resource
     *
     * Call Delete Resource and deleteResourceRelations
     *
     * Warning: Does not maintain version history.
     *
     * @param int $resourceid
     * @return array $response
     */
    public function cascadeDeleteResource($resourceid) {
        $resource = $this->cStore->readResource($resourceid);
        $success = $this->cStore->deleteResourceRelationsForResource($resource);
        $this->deleteResource($resource);

        if ($success)
            $response["result"] = "success";
        return $response;
    }

    /**
     * Make Assertion about Constellations
     *
     * Processes and adds assertions about the given constellelation IDs (in input).  Requires a type of assertion,
     * and currently supports "not_same" relations.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACException
     * @return string[] The response to send to the client
     */
    public function makeAssertion(&$input) {
        $response = array();
        if (!isset($input["assertion"]) || !isset($input["type"])) {
            throw new \snac\exceptions\SNACInputException("Must specify an assertion to make", 400);
        }

        $response["result"] = "failure";

        if (isset($input["constellationids"]) && is_array($input["constellationids"]) && count($input["constellationids"]) > 1) {
            switch($input["type"]) {
                case "not_same":
                    // Just in case, make sure there are no maybe-same links for these constellations
                    $this->removeMaybeSameConstellation($input);
                    $success = true;
                    for($i = 0; $i < count($input["constellationids"]) - 1; $i++) {
                        for($j = $i+1; $j < count($input["constellationids"]); $j++) {
                            $constellation1 = new \snac\data\Constellation();
                            $constellation1->setID($input["constellationids"][$i]);
                            $constellation2 = new \snac\data\Constellation();
                            $constellation2->setID($input["constellationids"][$j]);
                            $success = $success && $this->cStore->addNotSameAssertion($constellation1, $constellation2, $this->user, $input["assertion"]);
                        }
                    }
                    if ($success)
                        $response["result"] = "success";
                    else
                        $response["error"] = "Could not make assertions for all Constellation pairs";
                    break;
            }
        }

        $response["debug"] = $input;
        return $response;
    }

    /**
     * List Assertions about Constellations
     *
     * Lists assertions about the given constellelation IDs (in input).
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACException
     * @return string[] The response to send to the client
     */
    public function listAssertions(&$input) {
        $this->logger->debug("Listing Assertions For Constellation");
        $response = array();

        if (isset($input["constellationid"])) {
            // Editing the given constellation id by reading the database

            try {
                // Read the constellation
                $this->logger->debug("Reading constellation status & summary from the database");

                $cId = $input["constellationid"];
                $status = $this->cStore->readConstellationStatus($cId);

                // read the constellation into response
                $constellation = $this->cStore->readConstellation($cId, null, \snac\server\database\DBUtil::$READ_SHORT_SUMMARY);
                $this->logger->debug("Finished reading constellation from the database");
                $response["constellation"] = $constellation->toArray();

                $assertions = $this->cStore->listAssertions($constellation,\snac\server\database\DBUtil::$READ_SHORT_SUMMARY, $this->uStore);

                $response["assertions"] = array();
                if (isset($assertions) && $assertions) {
                    foreach ($assertions as $key => $assert) {
                        $response["assertions"][$key] = $assert->toArray();
                    }
                }

            } catch (\Exception $e) {
                // Leaving a catch block for logging purposes
                throw $e;
            }
        }
        return $response;

    }

    /**
     * Add Maybe-Same Relationship
     *
     * Adds maybe-same relationships between the given constellations in the input.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACException
     * @return string[] The response to send to the client
     */
    public function addMaybeSameConstellation(&$input) {
        $response = array();
        $assertion = "User-denoted maybe-same";
        if (isset($input["assertion"]) && $input["assertion"] != "") {
            $assertion = $input["assertion"];
        }

        $response["result"] = "failure";
        if (isset($input["constellationids"]) && is_array($input["constellationids"]) && count($input["constellationids"]) > 1) {
            $success = true;
            for($i = 0; $i < count($input["constellationids"]) - 1; $i++) {
                for($j = $i+1; $j < count($input["constellationids"]); $j++) {
                    $constellation1 = new \snac\data\Constellation();
                    $constellation1->setID($input["constellationids"][$i]);
                    $constellation2 = new \snac\data\Constellation();
                    $constellation2->setID($input["constellationids"][$j]);
                    $success = $success && $this->cStore->addMaybeSameLink($constellation1, $constellation2, $this->user, $assertion);
                }
            }
            if ($success)
                $response["result"] = "success";
            else
                $response["error"] = "One or more add maybe same link operations did not succeed";
        }

        $response["debug"] = $input;
        return $response;
    }

    /**
     * Remove Maybe-Same Relationship
     *
     * Removes the maybe-same relationships between the given constellations in the input.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACException
     * @return string[] The response to send to the client
     */
    public function removeMaybeSameConstellation(&$input) {
        $response = array();
        $response["result"] = "failure";
        if (isset($input["constellationids"]) && is_array($input["constellationids"]) && count($input["constellationids"]) > 1) {
            $success = true;
            foreach ($input["constellationids"] as $i=>$icid1) {
                foreach ($input["constellationids"] as $j=>$icid2) {
                    if ($icid1 != $icid2) {
                        $constellation1 = new \snac\data\Constellation();
                        $constellation1->setID($icid1);
                        $constellation2 = new \snac\data\Constellation();
                        $constellation2->setID($icid2);
                        $success = $success && $this->cStore->removeMaybeSameLink($constellation1, $constellation2);
                    }
                }
            }
            if ($success)
                $response["result"] = "success";
            else
                $response["error"] = "One or more remove maybe same link operations did not succeed";
        }

        $response["debug"] = $input;
        return $response;
    }

    /**
     * Reassign Constellation
     *
     * Reassigns the given constellation to a different user, setting it to be "locked editing" to that user, assuming the
     * administrator user has "Change Locks" permissions.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACException
     * @return string[] The response to send to the client
     */
    public function reassignConstellation(&$input) {
        $response = array();
        try {
            $this->logger->debug("Reassigning the constellation");
            if (isset($input["constellation"]) && isset($input["to_user"])) {
                $constellation = new \snac\data\Constellation($input["constellation"]);
                $toUser = new \snac\data\User($input["to_user"]);

                $logNote = "Constellation reassigned by " . $this->user->getUserName();
                $personalMessage = false;
                if (isset($input["message"]) && $input["message"] != "") {
                    $personalMessage = true;
                    $logNote = $input["message"];
                }

                // Get the full User object
                $toUser = $this->uStore->readUser($toUser);
                if ($toUser === false) {
                    throw new \snac\exceptions\SNACInputException("Bad user information given.", 400);
                }

                $currentStatus = $this->cStore->readConstellationStatus($constellation->getID());

                // Read the summary out of the database. if the version numbers match AND the constellation
                // is currently editing for the user, THEN unlock it.  Else, send back a note to the client with a failure

                // Read the current summary
                $current = $this->cStore->readConstellation($constellation->getID(), null, DBUtil::$READ_NRD);

                // If the admin user has the current version AND permission to change locks
                if ($current->getVersion() == $constellation->getVersion() && $this->hasPermission("Change Locks")) {
                    $result = $this->cStore->writeConstellationStatus($this->user, $constellation->getID(), "change locks",
                            $logNote);
                    $result = $this->cStore->writeConstellationStatus($toUser, $constellation->getID(), "locked editing",
                            "Constellation reassigned by " . $this->user->getUserName());



                    if (isset($result) && $result !== false) {
                        $this->logger->debug("successfully reassigned constellation");
                        $constellation->setVersion($result);
                        $response["constellation"] = $constellation->toArray();
                        $response["result"] = "success";

                        if ($toUser != null) {
                            // Send a message and email to the user asked to review:
                            $newest = $this->cStore->readConstellation($constellation->getID(), null, DBUtil::$READ_MICRO_SUMMARY);
                            $message = new \snac\data\Message();
                            $message->setToUser($toUser);
                            $message->setFromUser($this->user);
                            $message->setSubject("Constellation Sent to You");
                            $msgBody = "<p>A constellation was reassigned to you for editing.</p>";
                            if ($personalMessage) {
                                $msgBody .= "<p>".$logNote."</p>";
                            }
                            $name = "Unknown";
                            $this->logger->debug("Sending message for reviewer", $newest->toArray());
                            $prefName = $newest->getPreferredNameEntry();
                            if ($prefName != null)
                                $name = $prefName->getOriginal();
                            $msgBody .= "<div class=\"list-group list-group-constellationlist\"><a href=\""
                                .\snac\Config::$WEBUI_URL.'/details/'.
                                $newest->getID()."/".$newest->getVersion()."?preview=1\"".
                                "class=\"constellation constellation-review list-group-item list-group-item-success\">$name</a></div>";
                            $message->setBody($msgBody);

                            // Send the message
                            $this->uStore->writeMessage($message);

                            // Email the message, if needed
                            $this->mailer->sendUserMessage($message);
                        }

                    } else {

                        $this->logger->debug("could not reassign the constellation");
                        $response["result"] = "failure";
                        $response["error"] = "writing status failed";
                    }
                } else {
                    $this->logger->debug("constellation versions didn't match or no permissions");
                    $response["result"] = "failure";
                    $response["error"] = "other changes have been made to this constellation";
                    $response["constellation"] = $constellation->toArray();
                }
            } else {
                $this->logger->debug("no constellation or user given");
                $response["result"] = "failure";
                $response["error"] = "no constellation or user given";
            }
        } catch (\Exception $e) {
            $this->logger->error("unlocking constellation threw an exception");
            $response["result"] = "failure";
            throw $e;
        }
        return $response;
    }

    /**
     * Unlock Constellation
     *
     * Lowers the lock on a constellation from "currently editing" to "locked editing."  The constellation
     * must be given in the input.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACException
     * @return string[] The response to send to the client
     */
    public function unlockConstellation(&$input) {
        $response = array();
        try {
            $this->logger->debug("Lowering the lock on the constellation");
            if (isset($input["constellation"])) {
                $constellation = new \snac\data\Constellation($input["constellation"]);

                $currentStatus = $this->cStore->readConstellationStatus($constellation->getID());

                // Read the summary out of the database. if the version numbers match AND the constellation
                // is currently editing for the user, THEN unlock it.  Else, send back a note to the client with a failure

                // Read the current summary
                $current = $this->cStore->readConstellation($constellation->getID(), null, DBUtil::$READ_NRD);
                $info = $this->cStore->readConstellationUserStatus($constellation->getID());

                $inList = false;
                if ($info != null && $this->user->getUserID() == $info["userid"] &&
                        ($info["status"] == "currently editing" || $info["status"] == "needs review")) {
                    $inList = true;
                }

                // If this constellation is in the list of currently editing for the user OR the user has change locks permission, then unlock it
                if ($current->getVersion() == $constellation->getVersion() && ($inList || $this->hasPermission("Change Locks"))) {

                    $result = false;
                    if ($this->cStore->readConstellationStatus($constellation->getID(), -1) === "published") {
                        $this->logger->debug("re-publishing to unlock constellation");
                        $result = $this->cStore->writeConstellationStatus($this->user, $constellation->getID(),
                                        "published", "Republish: User canceled edit without making changes");
                        $this->updateIndexesAfterPublish($constellation->getID());
                    } else {
                        $result = $this->cStore->writeConstellationStatus($this->user, $constellation->getID(),
                                        "locked editing", "User finished editing constellation");
                    }

                    if (isset($result) && $result !== false) {
                        $this->logger->debug("successfully unlocked constellation");
                        $constellation->setVersion($result);
                        $response["constellation"] = $constellation->toArray();
                        $response["result"] = "success";


                    } else {

                        $this->logger->debug("could not unlock the constellation");
                        $response["result"] = "failure";
                        $response["error"] = "writing status failed";
                    }
                } else {
                    $this->logger->debug("constellation versions didn't match or was not in users currently editing list");
                    $response["result"] = "failure";
                    $response["error"] = "other changes have been made to this constellation";
                    $response["constellation"] = $constellation->toArray();
                }
            } else {
                $this->logger->debug("no constellation given to unlock");
                $response["result"] = "failure";
                $response["error"] = "no constellation given";
            }
        } catch (\Exception $e) {
            $this->logger->error("unlocking constellation threw an exception");
            $response["result"] = "failure";
            throw $e;
        }
        return $response;
    }

    /**
     * Send Constellation For Review
     *
     * Lowers the lock on a constellation from editing to "needs review."  This essentially puts the
     * constellation into the list of constellations needing review.  The constellation must be given in the input.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACException
     * @return string[] The response to send to the client
     */
    public function sendForReviewConstellation(&$input) {
        $response = array();
        try {
            $this->logger->debug("Marking the constellation as needs review");
            if (isset($input["constellation"])) {
                $constellation = new \snac\data\Constellation($input["constellation"]);

                $currentStatus = $this->cStore->readConstellationStatus($constellation->getID());

                // Read the summary out of the database. if the version numbers match AND the constellation
                // is currently editing for the user, THEN send it for review it.  Else, send back a note to the client with a failure

                // Read the current summary
                $current = $this->cStore->readConstellation($constellation->getID(), null, DBUtil::$READ_NRD);
                $info = $this->cStore->readConstellationUserStatus($constellation->getID());

                $inList = false;
                if ($info != null && $this->user->getUserID() == $info["userid"] &&
                        ($info["status"] == "currently editing" || $info["status"] == "locked editing")) {
                    $inList = true;
                }

                // If this constellation is in the list of currently editing for the user, then send it for review
                if ($current->getVersion() == $constellation->getVersion() && $inList) {

                    $toUser = null;
                    if (isset($input["reviewer"])) {
                        $tmpUser = new \snac\data\User($input["reviewer"]);
                        $toUser = $this->uStore->readUser($tmpUser);

                        // If the user doesn't exist, then don't allow the review to continue
                        if ($toUser === false) {
                            throw new \snac\exceptions\SNACInputException("Tried to send constellation for review to unknown user", 400);
                        }
                        if (!$this->uStore->hasPrivilegeByLabel($toUser, "Change Locks")) {
                            throw new \snac\exceptions\SNACInputException("Tried to send constellation for review to non-reviewer", 400);
                        }
                    }

                    $logNote = "User sending Constellation for review";
                    $personalMessage = false;
                    if (isset($input["message"]) && $input["message"] != null && $input["message"] != "") {
                        $logNote = $input["message"];
                        $personalMessage = true;
                    }
                    $result = $this->cStore->writeConstellationStatus($this->user, $constellation->getID(), "needs review",
                            $logNote, $toUser);


                    if (isset($result) && $result !== false) {
                        if ($toUser != null) {
                            // Send a message and email to the user asked to review:
                            $newest = $this->cStore->readConstellation($constellation->getID(), null, DBUtil::$READ_MICRO_SUMMARY);
                            $message = new \snac\data\Message();
                            $message->setToUser($toUser);
                            $message->setFromUser($this->user);
                            $message->setSubject("Constellation for review");
                            $msgBody = "<p>Please review my constellation.</p>";
                            if ($personalMessage) {
                                $msgBody .= "<p>".$logNote."</p>";
                            }
                            $name = "Unknown";
                            $this->logger->debug("Sending message for reviewer", $newest->toArray());
                            $prefName = $newest->getPreferredNameEntry();
                            if ($prefName != null)
                                $name = $prefName->getOriginal();
                            $msgBody .= "<div class=\"list-group list-group-constellationlist\"><a href=\""
                                .\snac\Config::$WEBUI_URL."/details/".
                                $newest->getID()."/".$newest->getVersion()."?preview=1\"".
                                "class=\"constellation constellation-review list-group-item list-group-item-success\">$name</a></div>";
                            $message->setBody($msgBody);

                            // Send the message
                            $this->uStore->writeMessage($message);

                            // Email the message, if needed
                            $this->mailer->sendUserMessage($message);
                        }
                        $this->logger->debug("successfully sent constellation for review");
                        $constellation->setVersion($result);
                        $response["constellation"] = $constellation->toArray();
                        $response["result"] = "success";
                    } else {
                        $this->logger->debug("could not send the constellation for review");
                        $response["result"] = "failure";
                        $response["error"] = "writing status failed";
                    }
                } else {
                    $this->logger->debug("constellation versions didn't match or was not in users currently editing list");
                    $response["result"] = "failure";
                    $response["error"] = "other changes have been made to this constellation";
                    $response["constellation"] = $constellation->toArray();
                }
            } else {
                $this->logger->debug("no constellation given to send for review");
                $response["result"] = "failure";
                $response["error"] = "no constellation given";
            }
        } catch (\Exception $e) {
            $this->logger->error("sending constellation for review threw an exception");
            $response["result"] = "failure";
            throw $e;
        }
        return $response;
    }

    /**
     * Publish Constellation
     *
     * Updates the status of the given input's constellation to "published."  On successful publish, this method
     * also updates the Elastic Search indices to include the new version of this Constellation, if ES is being used
     * in this install.
     *
     * @param string[] $input Input array from the Server object
     * @throws \Exception
     * @return string[] The response to send to the client
     */
    public function publishConstellation(&$input) {

        $response = array();
        try {
            $this->logger->debug("Publishing constellation");
            if (isset($input["constellation"])) {
                $constellation = new \snac\data\Constellation($input["constellation"]);

                // Check the status of the constellation.  Make sure the input has the old version number (read the summary)
                // and then only publish if the user has permission (it was locked to them, etc).

                $current = $this->cStore->readConstellation($constellation->getID(), null, DBUtil::$READ_NRD);

                $info = $this->cStore->readConstellationUserStatus($constellation->getID());
                if (!$info) {
                    throw new \snac\exceptions\SNACDatabaseException("The current constellation did not have a valid status", 403);
                }
                $currentStatus = $info["status"];
                $currentUserID = $info["userid"];
                $currentNote = $info["note"];

                $inList = false;
                if ($currentUserID == $this->user->getUserID() &&
                    ($currentStatus == 'currently editing' || $currentStatus == 'locked editing')) {
                        $inList = true;
                    }

                $result = false;

                // If this constellation is the correct version, and the user was editing it, then publish it
                if ($current->getVersion() == $constellation->getVersion() && $inList) {
                    $message = $input["message"] ?? "User published constellation";
                    $result = $this->corePublish($current,$message);
                }

                if (isset($result) && $result !== false) {
                    $this->logger->debug("successfully published constellation");
                    // Return the passed-in constellation from the user, with the new version number
                    $constellation->setVersion($result);
                    $constellation->setArkID($current->getArk()); // corePublish updates current's ARK
                    $response["constellation"] = $constellation->toArray();
                    $response["result"] = "success";

                    $this->updateIndexesAfterPublish($constellation->getID());
                } else {
                    $this->logger->debug("could not publish the constellation");
                    $response["result"] = "failure";
                    $response["error"] = "cannot publish an out-of-date copy of the constellation";
                }
            } else {
                $this->logger->debug("no constellation given to publish");
                $response["result"] = "failure";
                $response["error"] = "missing constellation information";
            }
        } catch (\Exception $e) {
            $this->logger->error("publishing constellation threw an exception");
            $response["result"] = "failure";
            throw $e;
        }
        return $response;

    }

    /**
     * Insert and Publish Constellation
     *
     * Takes a new constellation object and inserts it into the database and publishes it.
     *
     * @param string[] $input Input array from the Server object
     * @throws \Exception
     * @return string[] The response to send to the client
     */
    public function insertAndPublishConstellation(&$input) {
        $constellation = $this->writeConstellation($input);
        $response = $this->publishConstellation($constellation);
        return $response;
    }

    /**
     * Publish Functionality
     *
     * This method actually does the publishing of a constellation.  If the constellation does not
     * have an ARK, it is assigned one (temporary or permanent depending on the SANDBOX_MODE config
     * variable.  It then updates the status to published.
     *
     * @param \snac\data\Constellation $constellation The constellation to publish
     * @return integer|boolean Returns the new version number on success or false on failure.
     */
    protected function corePublish(&$constellation,$message="User published constellation") {
        if ($constellation->getArk() === null) {
            // We must mint an ark
            $arkManager = new \ark\ArkManager();

            $newArk = null;
            // Mint a temporary ark if we are in testing mode, else mint real ark
            if (\snac\Config::$SANDBOX_MODE) {
                $newArk = $arkManager->mintTemporaryArk();
            } else {
                $newArk = $arkManager->mintArk();
            }
            $microConstellation = new \snac\data\Constellation();
            $microConstellation->setID($constellation->getID());
            $microConstellation->setVersion($constellation->getVersion());
            $microConstellation->setArkID($newArk);
            $microConstellation->setEntityType($constellation->getEntityType());
            $microConstellation->setOperation(\snac\data\Constellation::$OPERATION_UPDATE);

            $written = $this->cStore->writeConstellation($this->user, $microConstellation,
            "System assigning new ARK to constellation", "locked editing");
            if ($written !== false && $written != null) {
                $result = $written->getVersion();
                unset($written);
            }
            $constellation->setArkID($newArk);
        }

        // If this is published, then it should point to itself in the lookup table.
        $selfDirect = array($constellation);
        $this->cStore->updateConstellationLookup($constellation, $selfDirect);

        return $this->cStore->writeConstellationStatus($this->user, $constellation->getID(),
                                                        "published", $message);
    }

    /**
     * Update Indexes after a publish
     *
     * Updates the extra indexes.  After a constellation has been published, this should be called
     * to update the status of the constellation in the various indices (Elastic Search, Neo4J).
     *
     * @param  integer $icid Identity Constellation id to index
     */
    protected function updateIndexesAfterPublish($icid) {
        $this->logger->debug("Updating indexes after publish");
        // Read in the constellation from the database to update elastic search
        //      currently, we need NRD, names, relations and resource relations (for counts)
        /*$published = $this->cStore->readPublishedConstellationByID($icid,
            DBUtil::$READ_NRD |
            DBUtil::$READ_ALL_NAMES |
            DBUtil::$READ_RELATIONS |
            DBUtil::$READ_RESOURCE_RELATIONS);*/
        $published = $this->cStore->readPublishedConstellationByID($icid); // reading the entire constellation now

        // Update the Elastic Search Indices
        $this->elasticSearch->writeToNameIndices($published);

        // Update the Postgres Indices
        $this->cStore->updateNameIndex($published);

        // Update the Neo4J Indices
        $this->neo4J->updateIdentityIndex($published);
    }

    /**
     * Delete Constellation
     *
     * Updates the status of the given input's constellation to "deleted."  On successful delete, this method
     * also updates the Elastic Search indices to remove this Constellation, if ES is being used
     * in this install.
     *
     * @param string[] $input Input array from the Server object
     * @throws \Exception
     * @return string[] The response to send to the client
     */
    public function deleteConstellation(&$input) {

        $response = array();
        try {
            $this->logger->debug("Deleting constellation");
            if (isset($input["constellation"])) {
                $constellation = new \snac\data\Constellation($input["constellation"]);

                // Check the status of the constellation.  Make sure the input has the old version number (read the summary)
                // and then only publish if the user has permission (it was locked to them, etc).

                $current = $this->cStore->readConstellation($constellation->getID(), null, DBUtil::$READ_NRD);

                $info = $this->cStore->readConstellationUserStatus($constellation->getID());
                if ($info === null) {
                    throw new \snac\exceptions\SNACDatabaseException("The current constellation did not have a valid status", 403);
                }
                $currentStatus = $info["status"];
                $currentUserID = $info["userid"];
                $currentNote = $info["note"];


                $inList = false;
                if ($currentUserID == $this->user->getUserID() &&
                    ($currentStatus == 'currently editing' || $currentStatus == 'locked editing')) {
                        $inList = true;
                    }

                $result = false;

                // If this constellation is the correct version, and the user was editing it, then delete it
                if ($current->getVersion() == $constellation->getVersion() && $inList) {

                    // Update the constellation status to deleted
                    $result = $this->cStore->writeConstellationStatus($this->user, $constellation->getID(),
                                                                        "deleted", "User deleted constellation");
                }

                // If the update worked, then finish out the delete
                if (isset($result) && $result !== false) {
                    $this->logger->debug("successfully published constellation");
                    // Return the passed-in constellation from the user, with the new version number
                    $constellation->setVersion($result);
                    $response["constellation"] = $constellation->toArray();
                    $response["result"] = "success";

                    // Delete from Elastic Search Indices
                    $this->elasticSearch->deleteFromNameIndices($constellation);

                    // Delete from Postgres Indices
                    $this->cStore->deleteFromNameIndex($constellation);

                    // Delete from Neo4J Indices
                    $this->neo4J->deleteConstellation($constellation);

                    // Since the Constellation still "exists" we should leave it in the DAG table

                } else {
                    $this->logger->debug("could not delete the constellation");
                    $response["result"] = "failure";
                    $response["error"] = "cannot delete an out-of-date copy of the constellation";
                }
            } else {
                $this->logger->debug("no constellation given to delete");
                $response["result"] = "failure";
                $response["error"] = "missing constellation information";
            }
        } catch (\Exception $e) {
            $this->logger->error("deleting constellation threw an exception");
            $response["result"] = "failure";
            throw $e;
        }
        return $response;

    }

    /**
     * Read Constellation
     *
     * Looks for a constellationid, arkid, or testid in the input, and then reads the constellation data and
     * creates a Constellation object.  The object is converted to an array and put in the response to send to the
     * user.
     *
     * If given a constellationid, it reads the constellation from the database.  If trying to read a constellation
     * without a published version, an exception is thrown.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACInputException
     * @return string[] The response to send to the client
     */
    public function readConstellation(&$input) {
        $this->logger->debug("Reading constellation");
        $reponse = array();
        $constellation = null;

        try {
            $flags = 0;
            if (isset($input["type"]) && $input["type"] == "summary")
                $flags = \snac\server\database\DBUtil::$READ_ALL_BUT_RELATIONS_AND_META;
            else if (isset($input["type"]) && $input["type"] == "summary_meta")
                $flags = \snac\server\database\DBUtil::$READ_ALL_BUT_RELATIONS;
            $constellations = $this->readConstellationFromDatabase($input, false, $flags);
            if ($constellations === null) {
                throw new \snac\exceptions\SNACInputException("Constellation does not exist", 404);
            } else if (count($constellations) > 1) {
                // Send back multiple constellations
                $response["constellation"] = array();
                foreach ($constellations as $constellation) {
                    array_push($response["constellation"], $constellation->toArray());
                }
                $response["result"] = "success-notice";
                $response["message"] = [
                    "text" => "Please update your cache, the Constellation you requested has been split.",
                    "info" => [
                        "type" => "split"
                    ]
                ];
            } else {
                // Normal condition (one constellation)

                $constellation = $constellations[0];

                if (\snac\Config::$USE_NEO4J) {
                    $this->neo4J->checkHoldingInstitutionStatus($constellation);
                }

                $editable = false;
                $userStatus = $this->cStore->readConstellationUserStatus($constellation->getID());
                if ($this->user != null) {
                    if ($userStatus['userid'] == $this->user->getUserID() && $userStatus["status"] == 'locked editing') {
                        $editable = true;
                    }
                }

                if ($userStatus["status"] == "published" || $editable) {
                    $constellation->setStatus("editable");
                } else if ($this->hasPermission("Change Locks")) {
                    if ($userStatus["status"] == 'needs review') {
                        $constellation->setStatus("reviewable");
                    }
                    $editingUser = new \snac\data\User();
                    $editingUser->setUserID($userStatus["userid"]);
                    $editingUser = $this->uStore->readUser($editingUser);
                    if ($editingUser)
                        $response["editing_user"] = $editingUser->toArray();
                }

                $response["result"] = "success";
                if ((isset($input["arkid"]) && $input["arkid"] != $constellation->getArk()) ||
                    (isset($input["constellationid"]) && $input["constellationid"] != $constellation->getID())) {

                    $response["result"] = "success-notice";
                    $response["message"] = [
                        "text" => "Please update your cache, the Constellation you requested has been merged into "
                        . $constellation->getArk() . ".",
                        "info" => [
                            "type" => "merged",
                            "redirect" => $constellation->getArk()
                        ]
                    ];
                }

                $response["maybesame_count"] = $this->cStore->countMaybeSameConstellations($constellation->getID());

                $this->logger->debug("Finished checking constellation status against the user");
                $response["constellation"] = $constellation->toArray();
            }
            $this->logger->debug("Serialized constellation for output to client");
        } catch (Exception $e) {
            $response["error"] = $e;
            $response["result"] = "failure";
        }
        return $response;

    }

    /**
     * Get Constellation History
     *
     * Gets the version history information for the constellation defined on input, up to
     * the given version (or public version).  Only returns the publicly-available versions
     * of the constellation, such as published, tombstoned, deleted, or ingest cpf.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function getConstellationHistory(&$input) {
        $this->logger->debug("Reading constellation history");
        $reponse = array();
        $constellation = null;

        try {
            // Read the constellation itself
            $constellations = $this->readConstellationFromDatabase($input);
            if ($constellations == null || count($constellations) > 1) {
                throw new \snac\exceptions\SNACInputException("Constellation does not exist", 404);
            }
            $constellation = $constellations[0];
            $response["constellation"] = $constellation->toArray();

            // TODO: This should also change to going through objects and calling toArray()
            $history = $this->cStore->listVersionHistory($constellation->getID(), $constellation->getVersion(), true);
            $response["history"] = $history;

            $this->logger->debug("Serialized constellation for output to client");
        } catch (Exception $e) {
            $response["error"] = $e;
        }
        return $response;

    }

    /**
     * Read Constellation From Database
     *
     * Asks the Constellation Store (DBUtil) for the constellation requested, and returns it if it exists.
     *
     * If given a constellationid, it reads the constellation from the database.  If trying to read a constellation
     * without a published version, an exception is thrown.
     *
     * @param string[] $input Input array from the Server object
     * @param boolean $includeMaintenanceHistory optional True will include maintenance history, false (default) will not
     * @param boolean $flags optional Flags to set for the read.  If left at 0, the full constellation will be read.
     * @throws \snac\exceptions\SNACInputException
     * @return null|\snac\data\Constellation[] A list of constellation objects (or null)
     */
    public function readConstellationFromDatabase(&$input,  $includeMaintenanceHistory=false, $flags = 0) {
        $constellation = null;
        $readFlags = \snac\server\database\DBUtil::$FULL_CONSTELLATION;

        if ($flags !== 0)
            $readFlags = $flags;

        if ($includeMaintenanceHistory) {
            $readFlags = $readFlags | \snac\server\database\DBUtil::$READ_MAINTENANCE_INFORMATION;
        }

        $this->logger->debug("Getting the current ICIDs for the requested constellation");

        $constellations = array();
        $icids = array();

        if (isset($input["arkid"])) {
            // get icids for the given ark id
            $icids = $this->cStore->getCurrentIDsForARK($input["arkid"]);
            if (empty($icids)) {
                // This means that the Constellation doesn't have a published version!
                throw new \snac\exceptions\SNACInputException("Constellation with ark " .
                        $input["arkid"] . " does not have a published version.", 404);
            }

        } else if (isset($input["constellationid"])) {
            if (isset($input["version"])) {
                // if asking for a specific version, then just try to read this
                // id and version number.

                $this->logger->debug("Reading specific constellation from the database, flags=$readFlags");
                $constellation = $this->cStore->readConstellation(
                        $input["constellationid"],
                        $input["version"],
                        $readFlags);
                if ($constellation === false) {
                    throw new \snac\exceptions\SNACInputException("Constellation with id " .
                            $input["constellationid"] . " does not have version" .
                            $input["version"] . ".", 404);
                }
                $this->logger->debug("Finished reading constellation from the database");
                return array($constellation);

            }

            $icids = $this->cStore->getCurrentIDsForID($input["constellationid"]);
            if (empty($icids)) {
                // This means that the Constellation doesn't have a published version!
                throw new \snac\exceptions\SNACInputException("Constellation with id " .
                        $input["constellationid"] . " does not have a published version.", 404);
            }

        } else if (isset($input["sameas"])) {
            // get icids for the given ark id
            $icids = $this->cStore->getCurrentIDsForOtherID($input["sameas"]);
            if (empty($icids)) {
                // This means that the Constellation doesn't have a published version!
                throw new \snac\exceptions\SNACInputException("Constellation with sameas ID " .
                        $input["sameas"] . " does not have a published version.", 404);
            }
        }



        $this->logger->debug("Reading constellation(s) from the database, flags=$readFlags");

        // If we have gotten here, we have a list of icids to read.  It is probably just one,
        // but may be multiple.
        foreach ($icids as $icid) {
            $constellation = $this->cStore->readPublishedConstellationByID($icid, $readFlags);
            if ($constellation !== false) {
                array_push($constellations, $constellation);
            }
        }

        if (count($constellations) == 0) {
            throw new \snac\exceptions\SNACInputException("Constellation does not exist.", 404);
        }

        $this->logger->debug("Finished reading constellation from the database");

        return $constellations;

    }


    /**
     * Checkout Constellation
     *
     * Similar to editConstellation, this method returns a Constellation on the response.  If the client provided
     * an ark id, this constellation is generated by using the EAC-CPF parser.  If the client provided a
     * constellation id, it upgrades the status to "currently editing" and then returns the constellation in the response.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACPermissionException
     * @return string[] The response to send to the client
     */
    public function checkoutConstellation(&$input) {
        $this->logger->debug("Checking out Constellation");
        $response = array();

        if (isset($input["constellation"])) {
            $constellation = new \snac\data\Constellation($input["constellation"]);
            try {
                // Read the constellation
                $this->logger->debug("Reading constellation status from the database");

                $cId = $constellation->getID();
                $info = $this->cStore->readConstellationUserStatus($cId);
                if (!is_array($info)) {
                    throw new \snac\exceptions\SNACInputException("Constellation does not have a current version", 404);
                }

                $status = $info["status"];

                if ($info["userid"] === $this->user->getUserID() && $status === "currently editing") {
                    throw new \snac\exceptions\SNACConcurrentEditException("Constellation currently opened in another window", 403);
                }

                // If the current status is published
                // OR the constellation needs review and the user has permission to review (TODO)
                // then the user is allowed to edit.  If the user is already editing, then don't allow the reserve.
                if ( $status == "published" || ($status == "needs review" && $this->hasPermission("Change Locks"))) {
                    // Can edit this, so can also check it out

                    // lock the constellation to the user as locked editing
                    $success = $this->cStore->writeConstellationStatus($this->user, $cId, "locked editing");
                    if ($success === false) {
                        $this->logger->error("Writing Constellation Status failed", array("user"=>$this->user, "id"=>$cId));
                    }

                    $response["result"] = "success";
                } else {
                    throw new \snac\exceptions\SNACPermissionException("Constellation is currently locked to another user.", 403);
                }


            } catch (\Exception $e) {
                // Leaving a catch block for logging purposes
                throw $e;
            }
        }
        return $response;
    }

    /**
     * Edit Constellation
     *
     * Similar to readConstellation, this method returns a Constellation on the response.  If the client provided
     * an ark id, this constellation is generated by using the EAC-CPF parser.  If the client provided a
     * constellation id, it upgrades the status to "currently editing" and then returns the constellation in the response.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACPermissionException
     * @return string[] The response to send to the client
     */
    public function editConstellation(&$input) {
        $this->logger->debug("Editing Constellation");
        $response = array();

        if (isset($input["arkid"])) {
            // Editing the given ark id by reading querying the current HRT
            throw new \snac\exceptions\SNACInputException("Please provide a Constellation ID for editing.  Arks are not supported.", 400);

        } else if (isset($input["constellationid"])) {
            // Editing the given constellation id by reading the database

            try {
                // Read the constellation
                $this->logger->debug("Reading constellation from the database");

                $cId = $input["constellationid"];
                $info = $this->cStore->readConstellationUserStatus($cId);
                if (!is_array($info)) {
                    throw new \snac\exceptions\SNACInputException("Constellation does not have a current version", 404);
                }

                $status = $info["status"];

                if ($info["userid"] === $this->user->getUserID() && $status === "currently editing") {
                    throw new \snac\exceptions\SNACConcurrentEditException("Constellation currently opened in another window", 403);
                }

                // Should check the list of constellations for the user and only allow editing a "locked editing" constellation
                // if that constellation is attached to that user.  So, need to loop through the constellations for that user

                // Read the current summary
                $current = $this->cStore->readConstellation($cId, null, DBUtil::$READ_NRD);

                $inList = false;
                if ($info["userid"] === $this->user->getUserID() && $status === "locked editing") {
                    $inList = true;
                }

                // If the current status is published OR the user has that constellation locked editing (checked out to them),
                // OR the constellation needs review and the user has permission to review (TODO)
                // then the user is allowed to edit.
                if ( $status == "published" || $inList || ($status == "needs review" && $this->hasPermission("Change Locks"))) {
                    // Can edit this!

                    // lock the constellation to the user as currently editing
                    $success = $this->cStore->writeConstellationStatus($this->user, $cId, "currently editing");
                    if ($success === false) {
                        $this->logger->error("Writing Constellation Status failed", array("user"=>$this->user, "id"=>$cId));
                    }

                    $reviewNote = $this->cStore->readLastReviewStatusForConstellation($cId);
                    if ($reviewNote != null)
                        $response["review_note"] = $reviewNote;

                    // read the constellation into response
                    $constellation = $this->cStore->readConstellation($cId);

                    $this->logger->debug("Finished reading constellation from the database");
                    $response["constellation"] = $constellation->toArray();
                    $this->logger->debug("Serialized constellation for output to client");
                } else {
                    throw new \snac\exceptions\SNACPermissionException("Constellation is currently locked to another user.", 403);
                }


            } catch (\Exception $e) {
                // Leaving a catch block for logging purposes
                throw $e;
            }
        }
        return $response;
    }

    /**
     * Sub-Edit Constellation
     *
     * Similar to readConstellation, this method returns a Constellation on the response.  If the client provided
     * an ark id, this constellation is generated by using the EAC-CPF parser.  If the client provided a
     * constellation id, it upgrades the status to "currently editing" and then returns the constellation in the response.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACPermissionException
     * @return string[] The response to send to the client
     */
    public function subEditConstellation(&$input) {
        $this->logger->debug("Editing Constellation (Sub)");
        $response = array();

        if (isset($input["constellationid"])) {
            // Editing the given constellation id by reading the database

            try {
                // Read the constellation
                $this->logger->debug("Reading constellation from the database");

                $cId = $input["constellationid"];
                $status = $this->cStore->readConstellationStatus($cId);

                // Should check the list of constellations for the user and only allow editing a "locked editing" constellation
                // if that constellation is attached to that user.  So, need to loop through the constellations for that user

                // Read the current summary
                $current = $this->cStore->readConstellation($cId, null, DBUtil::$READ_NRD);

                $inList = false;
                $userList = $this->cStore->listConstellationsWithStatusForUser($this->user, "currently editing");
                foreach ($userList as $item) {
                    if ($item->getID() == $current->getID()) {
                        $inList = true;
                        break;
                    }
                }

                if ($inList) {
                    // Can continue editing this!

                    // read the constellation into response
                    $constellation = $this->cStore->readConstellation($cId);

                    $this->logger->debug("Finished reading constellation from the database");
                    $response["constellation"] = $constellation->toArray();
                    $response["result"] = "success";
                    $this->logger->debug("Serialized constellation for output to client");
                } else {
                    throw new \snac\exceptions\SNACPermissionException("Constellation is not currently being edited, so can not sub-edit.  Must be opened in edit first.", 403);
                }


            } catch (\Exception $e) {
                // Leaving a catch block for logging purposes
                throw $e;
            }
        } else {
            $response["result"] = "failure";
        }
        return $response;
    }

    /**
     * Check Mergability
     *
     * Checks if two Constellations, given by their ICIDs are mergeable.  If they are, this will
     * return boolean true.  If they are not, then this will return the Assertion object that
     * determines why they are non-mergeable or false if they are not mergeable because one or
     * both is currently checked out to another user.
     *
     * @param int $cId1 One Constellation ID
     * @param int $cId2 Another Constellation ID
     * @param int $cV1 First Constellation Version or null
     * @param int $cV2 Second Constellation Version or null
     * @return \snac\data\Assertion|boolean True if mergeable, false if unmergeable for editing reasons, or an
     *                                      Assertion if they are unmergeable because of a user-assertion
     */
    function isMergeable($cId1, $cId2, $cV1 = null, $cV2 = null) {

        if ($cId1 === $cId2)
            return null;

        if ($cV1 != null || $cV2 != null)
            return null;

        $status1 = $this->cStore->readConstellationStatus($cId1);
        $status2 = $this->cStore->readConstellationStatus($cId2);

        // If both are published, then check assertions
        if ($status1 == "published" && $status2 == "published") {
            $c1 = new \snac\data\Constellation();
            $c1->setID($cId1);
            $c2 = new \snac\data\Constellation();
            $c2->setID($cId2);
            $assert = new \snac\data\Assertion();
            $assert->addConstellation($c1);
            $assert->addConstellation($c2);
            $assert->setType("not_same");

            $result = $this->cStore->readAssertion($assert, $this->uStore);

            if ($result === false) {
                return true;
            } else {
                return $result;
            }

        }

        return null;
    }

    /**
     * Compute Constellation Diff
     *
     * Given two Constellation IDs in the input, this method reads the current version of both constellations
     * out of the database.  If they are both published, a diff of the Constellations are computed.  All data
     * components unique to Constellation 1 are returned in the "this" object; all data components unique to
     * Constellation 2 are returned in the "other" object; and all data components shared by both Constellations
     * are returned in the "intersection" object.
     *
     * If the optional parameter `$startMerge` is set to true (default is false), then this method will try to
     * check out both constellations to the current user.  User permissions to actually be able to check out the
     * Constellations is checked in the Server main code.
     *
     * @param string[] $input Input array from the Server object
     * @param boolean $startMerge optional If true, will try to check out the constellations to the user to start a merge.
     * @throws \snac\exceptions\SNACInputException
     * @throws \snac\exceptions\SNACDatabaseException
     * @return string[] The response to send to the client
     */
    public function diffConstellations(&$input, $startMerge=false) {
        $response = array();
        $this->logger->debug("Diffing constellations");

        if (isset($input["constellationid1"]) && isset($input["constellationid2"]) && is_numeric($input["constellationid1"]) && is_numeric($input["constellationid2"])) {
            // If two constellations were given
            try {
                $cId1 = $input["constellationid1"];
                $cId2 = $input["constellationid2"];
                $cV1 = null;
                if (isset($input["version1"]) && is_numeric($input["version1"]))
                    $cV1 = $input["version1"];

                $cId2 = $input["constellationid2"];
                $cV2 = null;
                if (isset($input["version2"]) && is_numeric($input["version2"]))
                    $cV2 = $input["version2"];

                $mergeable = $this->isMergeable($cId1, $cId2, $cV1, $cV2);

                // Right now, only published constellations can be merged, so that we can keep a "clean" history
                if ($mergeable === true) {
                    $response["mergeable"] = true;

                    // If they asked to start the merge, then check these constellations out to that user as
                    // CURRENTLY EDITING.  This is the same level of modification as doing an edit, so we don't
                    // want the user to be able to open them for editing unless they unlock them.
                    if ($startMerge === true) {
                        $this->logger->debug("User is requesting to diff the constellations for a merge");

                        // lock the constellation to the user as currently editing
                        $success1 = $this->cStore->writeConstellationStatus($this->user, $cId1, "currently editing");
                        if ($success1 === false) {
                            $this->logger->error("Writing Constellation Status failed", array("user"=>$this->user, "id"=>$cId1));
                            throw new \snac\exceptions\SNACDatabaseException("Could not open the Constellation $cId1 for Editing", 403);
                        }
                        $success2 = $this->cStore->writeConstellationStatus($this->user, $cId2, "currently editing");
                        if ($success2 === false) {
                            $this->logger->error("Writing Constellation Status failed", array("user"=>$this->user, "id"=>$cId2));

                            // Must unlock the first constellation if the second one failed
                            if ($success1 === true) {
                                $this->logger->debug("re-publishing to unlock constellation");
                                $result = $this->cStore->writeConstellationStatus($this->user, $cId1,
                                                "published", "Republish: An error occurred when trying to merge");
                                $this->updateIndexesAfterPublish($cId1);
                            }

                            throw new \snac\exceptions\SNACDatabaseException("Could not open the Constellation $cId2 for Editing", 403);
                        }
                    }
                } else {
                    $response["mergeable"] = false;
                    if ($mergeable !== null) {
                        $response["assertion"] = $mergeable->toArray();
                    }
                }
                $this->logger->debug("Reading Constellations from the database");
                $constellation1 = $this->cStore->readConstellation($cId1, $cV1, \snac\server\database\DBUtil::$FULL_CONSTELLATION);
                $constellation2 = $this->cStore->readConstellation($cId2, $cV2, \snac\server\database\DBUtil::$FULL_CONSTELLATION);

                $this->logger->debug("Starting Diff");
                $diffParts = $constellation1->diff($constellation2);

                $this->logger->debug("Finished Diff");

                if ($diffParts["this"] !== null)
                    $response["constellation1"] = $diffParts["this"]->toArray();
                else
                    $response["constellation1"] = null;

                if ($diffParts["other"] !== null)
                    $response["constellation2"] = $diffParts["other"]->toArray();
                else
                    $response["constellation2"] = null;

                if ($diffParts["intersection"] !== null)
                    $response["intersection"] = $diffParts["intersection"]->toArray();
                else {
                    $c = new \snac\data\Constellation();
                    $response["intersection"] = $c->toArray();
                }

            } catch (\Exception $e) {
                // Leaving a catch block for logging purposes
                throw $e;
            }

        } else {
            throw new \snac\exceptions\SNACInputException("Diff requires two constellation IDs", 400);
        }

        return $response;
    }

    /**
     * Merge Constellations
     *
     * Given a constellation object and two constellation ids, this method will create a new Constellation
     * object and store it in the database (as the merged version of the two ids).  Then, it will tombstone
     * the Constellations at each of those IDs and point them to the merged version.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACPermissionException
     * @throws \snac\exceptions\SNACInputException
     * @throws \snac\exceptions\SNACDatabaseException
     * @return string[] The response to send to the client
     */
    function mergeConstellations(&$input) {
        $response = array();
        $this->logger->debug("Merging constellations");

        if (isset($input["constellationids"]) && is_array($input["constellationids"]) && isset($input["constellation"])) {

            if (count($input["constellationids"]) < 2) {
                throw new \snac\exceptions\SNACInputException("Must merge at least 2 Constellations", 400);
            }

            $constellation = new \snac\data\Constellation($input["constellation"]);
            if ($constellation->isEmpty()) {
                throw new \snac\exceptions\SNACInputException("Merged constellation is empty", 400);
            }

            $info = array();
            foreach ($input["constellationids"] as $cId) {
                if (!is_numeric($cId)) {
                    throw new \snac\exceptions\SNACInputException("Constellation ID $cId is not correctly formatted", 400);
                }

                $info[$cId] = $this->cStore->readConstellationUserStatus($cId);

                if (!is_array($info[$cId])) {
                    throw new \snac\exceptions\SNACInputException("Constellation $cId does not have a current version", 404);
                }

                if ($this->user->getUserID() !== $info[$cId]["userid"]) {
                    // This constellation is NOT checked out to this user, and so we cannot allow the merge
                    // to continue
                    throw new \snac\exceptions\SNACPermissionException("User trying to merge constellations not checked out to them", 403);
                }
            }

            // We have multiple constellation ids that should be merged and the "merged" copy of the constellation
            // ACTUALLY DOING THE MERGING STEPS IN THE SYSTEM

            // Read parts of the to-merge constellations (need NRD and Sources and NameEntries)
            $originals = array();
            foreach ($input["constellationids"] as $cId) {
                $originals[$cId] = $this->cStore->readConstellation($cId, null,
                        \snac\server\database\DBUtil::$READ_NRD | \snac\server\database\DBUtil::$READ_OTHER_EXCEPT_RELATIONS
                        | \snac\server\database\DBUtil::$READ_ALL_NAMES);
            }

            return $this->coreMerge($constellation, $originals);
        } else {
            throw new \snac\exceptions\SNACInputException("Merge requires two constellation IDs and a merged constellation", 400);
        }
    }

    /**
     * Core Merge Functionality
     *
     * Given a constellation object and a list of original constellations, this
     * method performs the merge and returns the final merged constellation in the
     * result data.
     *
     * This is a very complex method that handles all parts of the merge.  It follows a strict order of
     * operations to ensure that Source objects are copied to the new Constellation and that all SCM
     * objects are updated with correct Source citation ids before writing the merged Constellation.  It then
     * handles the writing/publishing and tombstoning so that the edit trail is appropriately stored.
     *
     * @param \snac\data\Constellation $constellation The new merged Constellation (in full)
     * @param \snac\data\Constellation[] $originals An array of original Constellations
     * @return string[] An associative array of result data to return
     */
    function coreMerge(&$constellation, &$originals) {

        // Create a version of the constellation with only Sources (for initialize step)
        $sourceConstellation = new \snac\data\Constellation();
        $sourceConstellation->setAllSources($constellation->getSources());
        $sourceConstellation->setOperation(\snac\data\AbstractData::$OPERATION_INSERT);

        // We need an entity type, so if one is not set, we'll use the first one for now
        if ($sourceConstellation->getEntityType() == null) {
            foreach ($originals as $c) {
                if ($c->getEntityType() != null) {
                    $sourceConstellation->setEntityType($c->getEntityType());
                    break;
                }
            }
        }


        $this->logger->debug("Writing initial sources-level constellation", $sourceConstellation->toArray());

        // Write the copy of the constellation with only Source objects
        $sourceConstellation = $this->cStore->writeConstellation($this->user, $sourceConstellation, "Loading Source objects", 'initialize');
        if ($sourceConstellation === false) {
            throw new \snac\exceptions\SNACDatabaseException("Could not write the merged constellation", 500);
        }

        // Update the constellation with the new sources, keeping a mapping to the old sources
        $constellation->setOperation(\snac\data\AbstractData::$OPERATION_UPDATE);
        $constellation->setID($sourceConstellation->getID());
        $constellation->setVersion($sourceConstellation->getVersion());
        $constellation->setAllSources(array()); // empty out the source list

        if ($constellation->getEntityType() == null)
            $constellation->setEntityType($sourceConstellation->getEntityType());

        $originalSources = array();
        foreach ($originals as $c) {
            $originalSources = array_merge($originalSources, $c->getSources());
        }
        $sourceMap = array();

        foreach ($sourceConstellation->getSources() as $source) {
            $source->setOperation(null); // remove operations, just in case
            $constellation->addSource($source);

            // put it in the mapping by original ID (we should find it!)
            foreach ($originalSources as $original) {
                if ($source->equals($original, false)) { // don't check id, version, or operation
                    $sourceMap[$original->getID()] = $source;
                    break;
                }
            }
        }

        // Merge the biogHists down into one
        $combinedBiogHist = new \snac\data\BiogHist();
        $combinedBiogHist->setOperation(\snac\data\AbstractData::$OPERATION_INSERT);
        foreach ($constellation->getBiogHistList() as $biogHist) {
            $combinedBiogHist->append($biogHist);
        }
        $constellation->removeAllBiogHists();
        $constellation->addBiogHist($combinedBiogHist);

        // Update all the SCMs across the Constellation
        // Note: If the Source in the citation didn't make it into the new merged Constellation,
        //       the citation link will be dropped
        foreach ($originalSources as $original) {
            $newSource = null;
            if (isset($sourceMap[$original->getID()]))
                $newSource = $sourceMap[$original->getID()];
            $constellation->updateAllSCMCitations($original, $newSource);
        }

        // Write the new constellation in full
        $mergedICIDs = array();
        $mergedArks = array();
        foreach ($originals as $c) {
            array_push($mergedICIDs, $c->getID());
            array_push($mergedArks, $c->getArk());
        }
        $mergeNoteArray = [
            "action" => "merge",
            "icids" => $mergedICIDs,
            "arks" => $mergedArks
        ];
        $mergeNote = json_encode($mergeNoteArray, JSON_PRETTY_PRINT);
        $written = $this->cStore->writeConstellation($this->user, $constellation, $mergeNote, 'merge split');
        $this->logger->debug("Wrote the merged constellation", $constellation->toArray());
        if ($written === false) {
            throw new \snac\exceptions\SNACDatabaseException("Could not write the merged constellation in full", 500);
        }

        // Publish the merged constellation and update the indexes
        $result = $this->corePublish($written);
        if (!isset($result) || $result === false) {
            $this->logger->debug("could not publish the constellation");
            throw new \snac\exceptions\SNACDatabaseException("Could not publish the merged constellation", 500);
        }
        $this->logger->debug("successfully published constellation");
        $this->updateIndexesAfterPublish($written->getID());

        // Tombstone the other constellations and remove them from the indexes
        $tombstoneNoteArray = [
            "action" => "merge",
            "icids" => [
                $written->getID()
            ],
            "arks" => [
                $written->getArk()
            ]
        ];
        $tombstoneNote = json_encode($tombstoneNoteArray, JSON_PRETTY_PRINT);

        foreach ($originals as $c) {
            $success = $this->cStore->writeConstellationStatus($this->user, $c->getID(),
                                                                "tombstone", $tombstoneNote);
            if ($success === false) {
                $this->logger->error("Writing Constellation Status failed",
                    array("user"=>$this->user, "id"=>$c->getID()));
                throw new \snac\exceptions\SNACDatabaseException("Could not tombstone Constellation " .
                    $c->getID(), 500);
            }
            $this->elasticSearch->deleteFromNameIndices($c);
            $this->cStore->deleteFromNameIndex($c);
            // redirect from c to written and delete c from the index
            $this->neo4J->redirectConstellation($c, $written);
        }

        // Remove maybe-same links between the originals, if they exist
        // This touches both directions and c->c, i.e. it is inefficient, but it should still work
        foreach ($originals as $c) {
            foreach ($originals as $d) {
                $this->cStore->removeMaybeSameLink($c, $d);
                $this->cStore->removeMaybeSameLink($d, $c);
            }
        }

        // Update any maybe-same links that point to an original to point to the written version
        foreach ($originals as $c) {
            $this->cStore->updateMaybeSameLinks($c, $written);
        }

        // Update the constellation lookup table
        // Note: corePublish() will update the lookup for written->written
        $redirectWritten = array($written);
        foreach ($originals as $c) {
            $this->cStore->updateConstellationLookup($c, $redirectWritten);
        }

        // Return the fully-completed constellation from the database
        $fullWritten = $this->cStore->readConstellation($written->getID());

        // Merge completed successfully!
        if ($fullWritten != null) {
            $response["result"] = "success";
            $response["constellation"] = $fullWritten->toArray();
        } else {
            $response["result"] = "failure";
        }

        return $response;
    }

    /**
     * Automatically Merge Constellations
     *
     * Merges constellations automatically, when given a list of ICIDs to merge
     * together.  The User must have the permissions to edit the constellations
     * and publish them in order to complete the merge.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACPermissionException
     * @throws \snac\exceptions\SNACInputException
     * @throws \snac\exceptions\SNACDatabaseException
     * @return string[] The response to send to the client
     */
    function autoMergeConstellations(&$input) {
        $response = array();
        $this->logger->debug("Merging constellations");

        if (isset($input["constellationids"]) && is_array($input["constellationids"])) {

            if (count($input["constellationids"]) < 2) {
                throw new \snac\exceptions\SNACInputException("Must merge at least 2 Constellations", 400);
            }

            $info = array();
            foreach ($input["constellationids"] as $cId) {
                if (!is_numeric($cId)) {
                    throw new \snac\exceptions\SNACInputException("Constellation ID $cId is not correctly formatted", 400);
                }

                $info[$cId] = $this->cStore->readConstellationUserStatus($cId);

                if (!is_array($info[$cId])) {
                    throw new \snac\exceptions\SNACInputException("Constellation $cId does not have a current version", 404);
                }

                // Only able to merge if the status is published OR locked editing to this user
                if (($info[$cId]["status"] == "published") ||
                        ($info[$cId]["status"] == "locked editing" && $this->user->getUserID() == $info[$cId]["userid"])) {
                    $success = $this->cStore->writeConstellationStatus($this->user, $cId, "currently editing");
                    if ($success) {
                        $info[$cId] = $this->cStore->readConstellationUserStatus($cId);
                    }
                }

                if ($info[$cId]["status"] != "currently editing" || $this->user->getUserID() !== $info[$cId]["userid"]) {
                    // Try to check out the constellation.  If it doesn't work, then we will cancel it
                    // TODOX
                    throw new \snac\exceptions\SNACPermissionException("User trying to merge constellations not checked out to them", 400);
                }
            }

            // We have multiple constellation ids that should be merged and the "merged" copy of the constellation
            // ACTUALLY DOING THE MERGING STEPS IN THE SYSTEM

            // Read full to-be-merged constellations
            $originals = array();
            foreach ($input["constellationids"] as $cId) {
                $originals[$cId] = $this->cStore->readConstellation($cId, null,
                    \snac\server\database\DBUtil::$FULL_CONSTELLATION);
                $this->logger->debug("Merging from", $originals[$cId] ? $originals[$cId]->toArray() : []);
            }

            $constellation = new \snac\data\Constellation();
            $constellation->setOperation(\snac\data\AbstractData::$OPERATION_INSERT);

            // Combine all the constellations into one
            foreach ($originals as $c) {
                $constellation->combine($c);
            }
            $this->logger->debug("Auto-Merged Constellation is ", $constellation->toArray());
            return $this->coreMerge($constellation, $originals);

        } else {
            throw new \snac\exceptions\SNACInputException("Auto merge requires at least two constellation IDs", 400);
        }
    }

    /**
     * List MaybeSames for Constellation
     *
     * This method looks up the constellation and any maybeSame relations (possible merges) for the constellation.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACPermissionException
     * @return string[] The response to send to the client
     */
    public function listMaybeSameConstellations(&$input) {
        $this->logger->debug("Listing MaybeSame For Constellation");
        $response = array();

        if (isset($input["constellationid"])) {
            // Editing the given constellation id by reading the database

            try {
                // Read the constellation
                $this->logger->debug("Reading constellation from the database");

                $cId = $input["constellationid"];
                $status = $this->cStore->readConstellationStatus($cId);

                // Right now, only published constellations can be merged, so that we can keep a "clean" history
                if ( $status == "published" ) {
                    $response["mergeable"] = true;
                } else {
                    $response["mergeable"] = false;
                }

                // read the constellation into response
                $constellation = $this->cStore->readConstellation($cId, null, \snac\server\database\DBUtil::$READ_SHORT_SUMMARY);
                $this->logger->debug("Finished reading constellation from the database");
                $response["constellation"] = $constellation->toArray();

                $maybeSame = $this->cStore->listMaybeSameConstellations($cId,\snac\server\database\DBUtil::$READ_SHORT_SUMMARY);

                $response["maybe_same"] = array();
                foreach ($maybeSame as $key => $ms) {
                    $response["maybe_same"][$key] = array(
                        "constellation" => $ms->toArray(),
                        "mergeable" => ($this->cStore->readConstellationStatus($ms->getID()) == "published")
                    );
                }

            } catch (\Exception $e) {
                // Leaving a catch block for logging purposes
                throw $e;
            }
        }
        return $response;
    }

    /**
     * Download/Serialize a Constellation
     *
     * This method handles the downloading of content in any type. Download tasks include serializing a
     * constellation as EAC-CPF XML, and downloading the XML (a string) as a file.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACInputException
     * @return string[] The response to send to the client
     */
    public function downloadConstellation($input) {
        if (!isset($input["type"])) {
            throw new \snac\exceptions\SNACInputException("No download type specified", 400);
        }

        $readFlags = \snac\server\database\DBUtil::$FULL_CONSTELLATION;
        $readFlags = $readFlags | \snac\server\database\DBUtil::$READ_MAINTENANCE_INFORMATION;
        $readFlags = $readFlags | \snac\server\database\DBUtil::$REDACT_MAINTENANCE_INFORMATION;
        $constellations = $this->readConstellationFromDatabase($input, false, $readFlags);
        if ($constellations == null || count($constellations) > 1) {
            throw new \snac\exceptions\SNACInputException("Constellation does not exist", 404);
        }
        $constellation = $constellations[0];

        // The downloaded version should include maybesame relations

        // Get the mayBeSameAs term from the database so we can populate the maybe same links
        $tmp = $this->cStore->searchVocabulary("relation_type", "mayBeSameAs");
        $maybeSameType = new \snac\data\Term();
        if (isset($tmp[0])) {
            $maybeSameType = $tmp[0];
        } else {
            $maybeSameType->setType("relation_type");
            $maybeSameType->setTerm("mayBeSameAs");
        }

        // Add the maybe same constellations into the downloaded version as Constellation Relations
        $maybesames = $this->cStore->listMaybeSameConstellations($constellation->getID(),\snac\server\database\DBUtil::$READ_MICRO_SUMMARY);
        foreach ($maybesames as $maybesame) {
            $relation = new \snac\data\ConstellationRelation();
            $relation->setSourceConstellation($constellation->getID());
            $relation->setSourceArkID($constellation->getArk());
            $relation->setTargetConstellation($maybesame->getID());
            $relation->setTargetArkID($maybesame->getArk());
            $relation->setTargetEntityType($maybesame->getEntityType());
            $relation->setContent($maybesame->getPreferredNameEntry()->getOriginal());
            $relation->setType($maybeSameType);
            $constellation->addRelation($relation);
        }

        $response = null;
        switch($input["type"]) {
            case "constellation_json":
                $response["file"] = array();
                $response["file"]["mime-type"] = "application/json";
                $response["file"]["filename"] = $this->arkToFilename($constellation->getArkID()).".json";
                $response["file"]["content"] = base64_encode(json_encode($constellation->toArray(), JSON_PRETTY_PRINT));
                break;
            case "eac-cpf":
                $response["file"] = array();
                $response["file"]["mime-type"] = "text/xml";
                $response["file"]["filename"] = $this->arkToFilename($constellation->getArkID()).".xml";
                $serializer = new \snac\util\EACCPFSerializer();
                $response["file"]["content"] = base64_encode($serializer->serialize($constellation));
                break;
            case "holdings":
                $icid = $input["constellationid"];
                $resources = $this->cStore->getRepoHoldings($icid);
                $fh = fopen('php://temp', 'rw'); # don't create a file, attempt to use memory instead
                fputcsv($fh, array_keys(current($resources))); // Add column headings
                foreach ( $resources as $row ) {
                    fputcsv($fh, $row);
                }
                rewind($fh);
                $csv = stream_get_contents($fh);
                fclose($fh);

                $response["file"] = array();
                $response["file"]["mime-type"] = "text/csv";
                $response["file"]["filename"] = $icid . "_holdings.csv";
                $response["file"]["content"] = base64_encode($csv);
                break;
            default:
                throw new \snac\exceptions\SNACInputException("Unknown download file type: " . $input["type"], 400);
        }

        return $response;
    }


    /**
    * Convert an ARK to Filename
    *
    * This method converts an ark with "ark:/" to a filename by stripping out everything up to and
    * including "ark:/", then replacing any slashes in the remainder with a hyphens.  If the string does
    * not include "ark:/", this method will just return the filename "constellation."
    *
    * This does not include the extension on the filename.
    *
    * @param string $ark The ark to convert
    * @return string The filename based on the ark (without an extension)
    */
    public function arkToFilename($ark) {
        $filename = "constellation";
        if (!stristr($ark, 'ark:/'))
            return $filename;

        $pieces = explode("ark:/", $ark);
        if (isset($pieces[1])) {
            $filename = str_replace('/', "-", $pieces[1]);
        }
        return $filename;
    }

    /**
     * List Constellations
     *
     * Lists the Constellations with a given status for any user.  If the requesting user needs permission
     * to actually get the list of constellations, this method also checks permissions.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACPermissionException
     * @return string[] The response to send to the client
     */
    public function listConstellations(&$input) {

        $status = "published";
        if (isset($input["status"]))
            $status = $input["status"];

        $hasPermission = false;

        switch ($status) {

            case "needs review":
                if ($this->hasPermission("Change Locks"))
                    $hasPermission = true;
                break;

            case "published":
                $hasPermission = true;
                break;

            //default is no permission
        }

        if (!$hasPermission) {
            //throw permission denied
            throw new \snac\exceptions\SNACPermissionException("User does not have permission to list constellations with this status", 403);
        }

        $list = $this->cStore->listConstellationsWithStatusForAny($status);

        //TODO: may want to rewrite this as a list of Constellation objects
        $response["results"] = array ();
        if ($list !== false) {
            foreach ($list as $constellation) {
                // Error handling
                if ($constellation->getPreferredNameEntry() == null) {
                    $this->logger->error("Constellation did not have name entry", $constellation->toArray());
                    continue;
                }

                $item = array (
                    "id" => $constellation->getID(),
                    "version" => $constellation->getVersion(),
                    "nameEntry" => ($constellation->getPreferredNameEntry() ? $constellation->getPreferredNameEntry()->getOriginal() : null)
                );
                $this->logger->debug("Listing (".$status.")", $item);
                array_push($response["results"], $item);
            }
        }
        // Give the needs review back in alphabetical order
        usort($response["results"],
            function ($a, $b) {
                return $a['nameEntry'] <=> $b['nameEntry'];
            });

        return $response;

    }

    /**
     * Read Relations for Constellation
     *
     * Reads the relations for the constellation (both in-edges and out-edges).  Returns the two
     * lists in the response.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     * @throws \snac\exceptions\SNACInputException
     */
    public function readConstellationRelations(&$input) {
        $response = array();

        $constellations = $this->readConstellationFromDatabase($input, false, \snac\server\database\DBUtil::$READ_MICRO_SUMMARY);

        if ($constellations === null || count($constellations) > 1) {
            throw new \snac\exceptions\SNACInputException("Constellation not found", 404);
        }

        // Use the first entry in the list
        $constellation = $constellations[0];

        // TODO: We need to fully implement Neo4J so that we can ask these questions of that system
        // For now, we'll hack it out.
        if (\snac\Config::$USE_NEO4J) {
        //if (false) {
            // If using Neo4J, then ask Neo4J.  It will be a faster response time.
            $return = array("in" => array(), "out" => array());

            $results = $this->neo4J->listConstellationInEdges($constellation);
            foreach ($results as $result) {
                array_push($return["in"],
                    array(
                        "constellation" => $this->cStore->readPublishedConstellationByID(
                            $result["constellation"]->getID(),
                            \snac\server\database\DBUtil::$READ_MICRO_SUMMARY)->toArray(),
                         "relation" => $result["relation"]->toArray()
                     )
                );
            }

            $results = $this->neo4J->listConstellationOutEdges($constellation);
            foreach ($results as $result) {
                array_push($return["out"],
                    array(
                        "constellation" => $this->cStore->readPublishedConstellationByID(
                            $result["constellation"]->getID(),
                            \snac\server\database\DBUtil::$READ_MICRO_SUMMARY)->toArray(),
                         "relation" => $result["relation"]->toArray()
                     )
                );
            }

            // Send the response back to the web client
            $response = $return;
            $response["result"] = "success";
        } else {
            // If not using Neo4J, then we must ask DBUtil to get the information from Postgres.
            $return = array("in" => array(), "out" => array());
            $this->logger->debug("Getting In Edges from Postgres");
            $results = $this->cStore->listConstellationInEdges($constellation);
            foreach ($results as $result) {
                array_push($return["in"], array("constellation" => $result["constellation"]->toArray(),
                                                "relation" => $result["relation"]->toArray()));
            }

            $this->logger->debug("Reading full constellation for out edges");
            $fullConstellation = $this->cStore->readPublishedConstellationByID($constellation->getID(),
                                        \snac\server\database\DBUtil::$READ_MICRO_SUMMARY
                                        | \snac\server\database\DBUtil::$READ_RELATIONS);

            $this->logger->debug("Parsing out edges and grabbing micro summaries");
            foreach ($fullConstellation->getRelations() as $rel) {
                $target = $this->cStore->readPublishedConstellationByID($rel->getTargetConstellation(),
                                                \snac\server\database\DBUtil::$READ_MICRO_SUMMARY);
                if ($target) {
                    array_push($return["out"], array(
                        "constellation" => $target->toArray(),
                        "relation" => $rel->toArray()
                    ));
                }
            }

            $this->logger->debug("Created postgres constellation relations response to the user");

            $response = $return;
            $response["result"] = "success";
        }
        return $response;
    }

    /**
     * Get Random Constellations
     *
     * Uses Elastic Search to get a random collection of published Constellations.  Then, takes the ES results and
     * looks them up in our database to get summary constellations for each of the most recently published versions.
     * Puts them as a list on the response for the client.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function getRandomConstellations(&$input) {
        $response = array();

        $withImages = false;
        if (isset($input["images"]) && $input["images"] == true) {
            $withImages = true;
        }

        $numConstellations = 30;
        if (isset($input["count"]) && is_numeric($input["count"]) && $input["count"] < 100) {
            $numConstellations = $input["count"];
        }

        if (\snac\Config::$USE_ELASTIC_SEARCH) {

            $results = $this->elasticSearch->listRandomConstellations(
                        \snac\Config::$ELASTIC_SEARCH_BASE_INDEX,
                        null,
                        $withImages,
                        $numConstellations);

            $return = array();
            foreach ($results as $i => $val) {
                if ($i >= $numConstellations) break;

                $related = new \snac\data\Constellation();
                $related->setID($val["_source"]["id"]);
                $related->setArkID($val["_source"]["arkID"]);
                $relatedName = new \snac\data\NameEntry();
                $relatedName->setOriginal($val["_source"]["nameEntry"]);
                $related->addNameEntry($relatedName);
                if ($withImages && $val["_source"]["hasImage"]) {
                    $image = new \snac\data\Image();
                    $image->setURL($val["_source"]["imageURL"]);
                    if (isset($val["_source"]["imageMeta"]) && $val["_source"]["imageMeta"] !== null) {
                        $meta = $val["_source"]["imageMeta"];
                        if (isset($meta["infoURL"])) {
                            $image->setInfoURL($meta["infoURL"]);
                        }
                        if (isset($meta["info"])) {
                            $image->setInfo($meta["info"]);
                        }
                        if (isset($meta["author"]) && isset($meta["author"]["name"])) {
                            $image->setAuthor($meta["author"]["name"]);
                        }
                        if (isset($meta["author"]) && isset($meta["author"]["url"])) {
                            $image->setAuthorURL($meta["author"]["url"]);
                        }
                        if (isset($meta["license"]) && isset($meta["license"]["name"])) {
                            $image->setLicense($meta["license"]["name"]);
                        }
                        if (isset($meta["license"]) && isset($meta["license"]["url"])) {
                            $image->setLicenseURL($meta["license"]["url"]);
                        }

                    }
                    $related->addImage($image);
                }
                array_push($return, $related->toArray());
            }

            $this->logger->debug("Created search response to the user", $return);

            // Send the response back to the web client
            $response["constellation"] = $return;
            $response["result"] = "success";
        } else {
            $response["result"] = "Not Using ElasticSearch";
        }
        return $response;
    }

    public function getFeaturedConstellations(&$input) {
        $response = array();

        $withImages = false;
        if (isset($input["images"]) && $input["images"] == true) {
            $withImages = true;
        }

        $numRandom = 5;
        if (isset($input["random"]) && is_numeric($input["random"]) && $input["random"] < 100) {
            $numRandom = $input["random"];
        }

        $numFeatured = 5;
        if (isset($input["featured"]) && is_numeric($input["featured"]) && $input["featured"] < 100) {
            $numFeatured = $input["featured"];
        }
        $numConstellations = $numRandom + $numFeatured;

        if (\snac\Config::$USE_ELASTIC_SEARCH) {

            $random = array();
            if ($numRandom > 0) {
                $random = $this->elasticSearch->listRandomConstellations(
                        \snac\Config::$ELASTIC_SEARCH_BASE_INDEX,
                        null,
                        $withImages,
                        $numRandom );
            }
            $featured = array();
            if ($numFeatured > 0) {
                $featured = $this->elasticSearch->listFeaturedConstellations(
                        \snac\Config::$ELASTIC_SEARCH_BASE_INDEX,
                        $numFeatured);
            }
            $results = array_merge($random,$featured);
            shuffle($results);

            $return = array();
            foreach ($results as $i => $val) {
                if ($i >= $numRandom+$numFeatured) break;

                $related = new \snac\data\Constellation();
                $related->setID($val["_source"]["id"]);
                $related->setArkID($val["_source"]["arkID"]);
                $relatedName = new \snac\data\NameEntry();
                $relatedName->setOriginal($val["_source"]["nameEntry"]);
                $related->addNameEntry($relatedName);
                if ($withImages && $val["_source"]["hasImage"]) {
                    $image = new \snac\data\Image();
                    $image->setURL($val["_source"]["imageURL"]);
                    if (isset($val["_source"]["imageMeta"]) && $val["_source"]["imageMeta"] !== null) {
                        $meta = $val["_source"]["imageMeta"];
                        if (isset($meta["infoURL"])) {
                            $image->setInfoURL($meta["infoURL"]);
                        }
                        if (isset($meta["info"])) {
                            $image->setInfo($meta["info"]);
                        }
                        if (isset($meta["author"]) && isset($meta["author"]["name"])) {
                            $image->setAuthor($meta["author"]["name"]);
                        }
                        if (isset($meta["author"]) && isset($meta["author"]["url"])) {
                            $image->setAuthorURL($meta["author"]["url"]);
                        }
                        if (isset($meta["license"]) && isset($meta["license"]["name"])) {
                            $image->setLicense($meta["license"]["name"]);
                        }
                        if (isset($meta["license"]) && isset($meta["license"]["url"])) {
                            $image->setLicenseURL($meta["license"]["url"]);
                        }

                    }
                    $related->addImage($image);
                }
                array_push($return, $related->toArray());
            }

            $this->logger->debug("Created search response to the user", $return);

            // Send the response back to the web client
            $response["constellation"] = $return;
            $response["result"] = "success";
        } else {
            $response["result"] = "Not Using ElasticSearch";
        }
        return $response;
    }

    /**
     * Get Recently Published
     *
     * Uses Elastic Search to get the most recently published Constellations.  Then, takes the ES results and
     * looks them up in our database to get summary constellations for each of the most recently published versions.
     * Puts them as a list on the response for the client.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function getRecentlyPublished(&$input) {
        $response = array();

        if (\snac\Config::$USE_ELASTIC_SEARCH) {

            $withImages = false;
            if (isset($input["images"]) && $input["images"] == true) {
                $withImages = true;
            }


            $results = $this->elasticSearch->listRecentlyUpdated(
                        \snac\Config::$ELASTIC_SEARCH_BASE_INDEX);

            $return = array();
            foreach ($results as $i => $val) {
                $related = new \snac\data\Constellation();
                $related->setID($val["_source"]["id"]);
                $related->setArkID($val["_source"]["arkID"]);
                $relatedName = new \snac\data\NameEntry();
                $relatedName->setOriginal($val["_source"]["nameEntry"]);
                $related->addNameEntry($relatedName);
                if ($withImages && $val["_source"]["hasImage"]) {
                    $image = new \snac\data\Image();
                    $image->setURL($val["_source"]["imageURL"]);
                    if (isset($val["_source"]["imageMeta"]) && $val["_source"]["imageMeta"] !== null) {
                        $meta = $val["_source"]["imageMeta"];
                        if (isset($meta["infoURL"])) {
                            $image->setInfoURL($meta["infoURL"]);
                        }
                        if (isset($meta["info"])) {
                            $image->setInfo($meta["info"]);
                        }
                        if (isset($meta["author"]) && isset($meta["author"]["name"])) {
                            $image->setAuthor($meta["author"]["name"]);
                        }
                        if (isset($meta["author"]) && isset($meta["author"]["url"])) {
                            $image->setAuthorURL($meta["author"]["url"]);
                        }
                        if (isset($meta["license"]) && isset($meta["license"]["name"])) {
                            $image->setLicense($meta["license"]["name"]);
                        }
                        if (isset($meta["license"]) && isset($meta["license"]["url"])) {
                            $image->setLicenseURL($meta["license"]["url"]);
                        }

                    }
                    $related->addImage($image);
                }
                array_push($return, $related->toArray());
            }

            $this->logger->debug("Created search response to the user", $return);

            // Send the response back to the web client
            $response["constellation"] = $return;
            $response["result"] = "success";
        } else {
            $response["result"] = "Not Using ElasticSearch";
        }
        return $response;
    }

    /**
     * Browse Constellations
     *
     * Reads the user input and performs the browse operation, returning
     * the list of constellations surrounding the given query (in alphabetical
     * order by preferred name entry).
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function browseConstellations(&$input) {
        $response = array();

        $term = "";
        $position = "after";
        if (isset($input["term"]) && $input["term"] != "") {
            $term = $input["term"];
            // only update the position if the term is not null
            if (isset($input["position"]) && ($input["position"] == "middle" || $input["position"] == "before"))
                $position = $input["position"];
        }
        $entityType = null;
        if (isset($input["entity_type"]))
            $entityType = $input["entity_type"];
        $icid = 0;
        if (isset($input["icid"]))
            $icid = $input["icid"];

        $results = $this->cStore->browseNameIndex($term, $position, $entityType, $icid);

        foreach ($results as $k => $result) {
            $constellation = new \snac\data\Constellation();
            $constellation->setID($result["ic_id"]);
            if (\snac\Config::$USE_NEO4J) {
                $this->neo4J->checkHoldingInstitutionStatus($constellation);
            }
            if ($constellation->hasFlag("holdingRepository"))
                $results[$k]["entity_type"] = "holdingRepository";
        }

        $response["results"] = $results;
        $response["result"] = "success";

        return $response;
    }

    /**
     * Search For Constellation
     *
     * Given a search term, starting point (0+), and a count of results, search SNAC for a
     * constellation matching that name heading and return the list of results.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function searchConstellations(&$input) {
        $response = array();

        // error condition
        if (!isset($input["term"]) || !isset($input["start"]) || !isset($input["count"])) {
            $this->logger->debug("Something was not set correctly", $input);
            return $response;
        }

        if ($input["entity_type"] === "")
            $input["entity_type"] = null;

        if (!isset($input["search_type"])) {
            $input["search_type"] = "default";
        }

        if (!isset($input["facets"])) {
            $input["facets"] = null;
        }

        if (!isset($input["biog_hist"])) {
            $input["biog_hist"] = false;
        }

        if (\snac\Config::$USE_ELASTIC_SEARCH) {
            switch($input["search_type"]) {
                case "autocomplete":
                    $response = $this->elasticSearch->searchMainIndexAutocomplete($input["term"], $input["entity_type"],
                                                                        $input["start"], $input["count"]);
                    break;
                case "advanced":
                    $response = $this->elasticSearch->searchMainIndexAdvanced($input["term"], $input["entity_type"],
                                                                        $input["start"], $input["count"], $input["facets"], $input["biog_hist"]);
                    break;
                default:
                    $response = $this->elasticSearch->searchMainIndexWithDegree($input["term"], $input["entity_type"],
                                                                            $input["start"], $input["count"], $input["facets"], $input["biog_hist"]);
            }


            $searchResults = array();
            // Update the ES search results to include information from the constellation
            foreach ($response["results"] as $k => $result) {
                $constellation = $this->cStore->readPublishedConstellationByID($result["id"], DBUtil::$READ_SHORT_SUMMARY);
                if (\snac\Config::$USE_NEO4J) {
                    $this->neo4J->checkHoldingInstitutionStatus($constellation);
                }
                $constellation = $constellation->toArray();
                $constellation["resource_count"] = $result["resources"];
                array_push($searchResults, $constellation);
            }
            $response["results"] = $searchResults;
            $response["count"] = $input["count"];
            $response["term"] = $input["term"];
            $response["search_type"] = $input["search_type"];

            // Limit the search results, if specified in the configuration
            if (isset(\snac\Config::$MAX_SEARCH_RESULT_PAGES) &&
                    $response["pagination"] > \snac\Config::$MAX_SEARCH_RESULT_PAGES)
                $response["pagination"] = \snac\Config::$MAX_SEARCH_RESULT_PAGES;

        }

        return $response;
    }

    /**
     * Search the Elastic Search Index
     *
     * Passes an ElasticSearch query directly to elastic search, but uses only the SEARCH
     * interface.  This should allow an outside user to query elastic search for results
     * without allowing access to update the indexes.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function elasticSearchQuery(&$input) {
        $response = array();

        if (isset($input["query"]) && !empty($input["query"])) {
            $esQuery = [
                "query" => $input["query"]
            ];
            if (isset($input["size"]) && is_numeric($input["size"]))
                $esQuery["size"] = $input["size"];
            if (isset($input["from"]) && is_numeric($input["from"]))
                $esQuery["from"] = $input["from"];


            $response["results"] = $this->elasticSearch->passthrough($esQuery);
            $response["result"] = "success";
        } else {
            $response["result"] = "failure";
        }

        return $response;
    }

    /**
     * Get Public User
     *
     * Gets the default public user, which only has permission to view and no dashboard permissions
     *
     * @return \snac\data\User Public user
     */
    public function getDefaultPublicUser() {
        //$user = $this->uStore->getPublicUser();
        $user = new \snac\data\User();

        return $user;
    }

    /**
     * Reconcile Constellation
     *
     * Given a Constellation on the input, this runs a staged Reconciliation Engine against the
     * database and returns the list of possible matches.
     *
     * @param string[] $input Input array from the Server object
     * @throws \snac\exceptions\SNACPermissionException
     * @return string[] The response to send to the client
     */
    public function reconcileConstellation(&$input) {
        $engine = new \snac\server\identityReconciliation\ReconciliationEngine();

        // Add stages to run
        $engine->addStage("SameAs");
        $engine->addStage("ElasticOriginalNameEntry");
        $engine->addStage("ElasticNameOnly");
        $engine->addStage("ElasticSeventyFive");
        $engine->addStage("MultiStage", "ElasticNameOnly", "SNACDegree");

        // Add post-processing stages
        $engine->addPostProcessingStage("OriginalLength");
        $engine->addPostProcessingStage("EntityTypeFilter");

        // The original-length-difference stage skewed the results beyond recognition.  It should
        // be re-considered before being included in the reconciliation process.  A lighter weighting
        // could make it beneficial.
        // $engine->addPostProcessingStage("OriginalLengthDifference");

        // Run the reconciliation engine against this identity
        $constellation = new \snac\data\Constellation($input["constellation"]);
        $engine->reconcile($constellation);


        $results = array();
        // Strip the Constellations out of the results and return them
        foreach ($engine->getResults() as $k => $v) {
            $results[$k] = $v->toArray();
        }
        return array("reconciliation" => $results, "result" => 'success');
    }

    /**
     * Read Report
     *
     * Reads the report the user requested from the database and returns it to the user.  If
     * the report doesn't exist, this method will return a failing result.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function readReport(&$input) {
        $reportName = "General Report";
        switch ($input["type"]) {
            case "holdings":
                $reportName = "Holdings";
                break;
            case "public":
                $reportName = "Public";
                break;
            case "outbound":               // Outbound data is generated on the fly, instead of being pulled from a precompiled report
                return $this->readAnalytics($input);
                break;
            case "nara":               // NARA data is generated on the fly, instead of being pulled from a precompiled report
                return $this->readNaraReport($input);
                break;
            case "general":
            default:
                break;
        }
        $report = $this->cStore->readReport($reportName);



        if ($report && $report != null && !empty($report))
            return array("result" => "success",
                         "reports" => json_decode($report["report"], true),
                         "timestamp" => $report["timestamp"]);


        return array("result" => "failure");
    }

    /**
     * Generate Report
     *
     * Generates the report asked for by the user, then stores it in the database for
     * later consumption.  A success/failure notice is returned to the user.  The user should
     * call readReport() to get the report back for viewing.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function generateReport(&$input) {
        $reportEngine = new \snac\server\reporting\ReportingEngine();
        $reportName = "General Report";
        switch ($input["type"]) {
            case "holdings":
                $reportName = "Holdings";
                $reportEngine->addReport("AllHoldingInstitutions");
                break;
            case "public":
                $reportName = "Public";
                $reportEngine->addReport("AllHoldingLocations");
                $reportEngine->addReport("NumConstellations");
                $reportEngine->addReport("NumConstellationsByType");
                $reportEngine->addReport("NumNewConstellationsThisWeek");
                $reportEngine->addReport("NumEditsThisWeek");
                $reportEngine->addReport("PublishesLastMonth");
                $reportEngine->addReport("ConstellationsConnectedResourcesPercentage");
                $reportEngine->addReport("ConstellationsConnectedConstellationsPercentage");
                break;
            case "general":
            default:
                $reportEngine->addReport("NumConstellations");
                $reportEngine->addReport("NumConstellationsByType");
                $reportEngine->addReport("TopEditorsThisWeek");
                $reportEngine->addReport("PublishesLastMonth");
                $reportEngine->addReport("TopHoldingInstitutions");
                $reportEngine->addReport("OutboundLinks");
                break;
        }
        $reportEngine->setPostgresConnector($this->cStore->sqlObj()->connectorObj());

        $report = json_encode($reportEngine->runReports(), JSON_PRETTY_PRINT);

        $this->cStore->storeReport($reportName, $report, $this->user);

        return array("result" => "success");
    }

    /**
     * Parse EAC and return result
     *
     * Parses and EAC-CPF file given on the input and returns the SNAC JSON object
     * as well as any errors that occurred during the conversion process.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function parseEACCPFToConstellation($input) {
        if (!isset($input["file"]) || !isset($input["file"]["mime-type"]) || !isset($input["file"]["content"])) {
            throw new \snac\exceptions\SNACInputException("No EAC-CPF file specified", 400);
        }

        $file = base64_decode($input["file"]["content"]);
        if (!stristr($file, "<eac-cpf")) {
            throw new \snac\exceptions\SNACInputException("File does not have EAC-CPF tag specified", 400);
        }

        \libxml_use_internal_errors(true);
        $testDoc = \simplexml_load_string($file);
        $testXml = explode("\n", $file);
        if (!$testDoc) {
            $errorText = "";
            $errors = \libxml_get_errors();
            foreach ($errors as $error) {
                 $errorText .= \display_xml_error($error, $xml);
            }
            \libxml_clear_errors();
            throw new \snac\exceptions\SNACInputException("File is not correctly-formatted XML:\n".$errorText, 400);
        }

        $response = array();

        $localVocab = new \snac\util\LocalVocabulary();
        $localVocab->setConstellationStore($this->cStore);
        $parser = new \snac\util\EACCPFParser();
        $parser->setVocabulary($localVocab);
        $constellation = $parser->parse($file);
        $errors = $parser->getMissing();

        $response["constellation"] = $constellation->toArray();
        $response["unparsed"] = $errors;

        if (empty($errors))
            $response["result"] = "success";
        else
            $response["result"] = "failure";

        return $response;
    }

    /**
     * Parse EAD and return result
     *
     * Calls EAD Parser on zip file given on the input and returns TSV files
     * as well as any errors that occurred during the conversion process.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function parseEADToTSV($input) {
        if (!isset($input["url"]) && (!isset($input["file"]) || !isset($input["file"]["mime-type"]) || !isset($input["file"]["content"]))) {
            throw new \snac\exceptions\SNACInputException("No zip file or url specified", 400);
        }

        $response = array();
        $parser = new \snac\util\EADParser();
        $output = null;

        if (isset($input["file"])) {
            $file = base64_decode($input["file"]["content"]);
            $output = $parser->parseZip($file);
        }

        if ($output && !is_array($output)) {
                $response["file"] = [
                    "mime-type" => "application/zip",
                    "content" => base64_encode($output)
                ];

                $response["result"] = "success";
        } else {
                // an error occurred
                $response["result"] = "failure";
                if (is_array($output))
                        $response["errors"] = $output;
        }
        return $response;
    }

    /**
     * VAlidate EAD and return result
     *
     * Calls EAD Parser on zip file given on the input and returns
     * any errors that occurred during the validation process.
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function validateEAD($input) {
        if (!isset($input["file"]) || !isset($input["file"]["mime-type"]) || !isset($input["file"]["content"])) {
            throw new \snac\exceptions\SNACInputException("No zip file or url specified", 400);
        }

        $response = array();
        $parser = new \snac\util\EADParser();

        $file = base64_decode($input["file"]["content"]);
        $errors = $parser->validateZip($file);

        if (empty($errors))
            $response["result"] = "success";
        else
            $response = [
                "result" => "failure",
                "errors" => $errors
            ];
        return $response;
    }

    /**
     * Add Constellation SameAs
     *
     * Adds External Links to a constellation
     *
     * @param integer $constellationID
     * @param string[] $sameAsUris Array of uris to link this constellation to
     * @return string[] The response to send to the client
     */
    public function addConstellationSameAs($constellationID, $sameAsUris) {
        $term = new \snac\data\Term;
        $term->setID(28225); // TODO: query vocab for the 'sameAs' term id
        $sameAs = new \snac\data\SameAs;
        $sameAs->setType($term);
        $sameAs->setOperation(\snac\data\AbstractData::$OPERATION_INSERT);

        // Make sameAs for each uri
        $sameAsList = [];
        foreach ($sameAsUris  as $uri) {
            $newSameAs = clone $sameAs;
            $newSameAs->setURI($uri);
            $sameAsList[] = $newSameAs;
        }

        //  Check out constellation and get updated version.
        $input = [];
        $input["constellationid"] = $constellationID;
        $editedConstellation = $this->editConstellation($input);
        $newVersion = $editedConstellation["constellation"]["version"];

        $constellation = new \snac\data\Constellation;
        $constellation->setID($constellationID);
        $constellation->setVersion($newVersion);

         // Add SameAs objects
        foreach ($sameAsList as $sameAs) {
            $constellation->addOtherRecordID($sameAs);
        }

        // Set input for writing SameAs to constellation
        $input["constellation"] = $constellation->toArray();
        $this->logger->debug("going to write constellation: ", $constellation->toArray());
        $writtenResult = $this->writeConstellation($input);

        // Publish
        $result = $this->publishConstellation($writtenResult);

        return $result;
    }



    /**
     * Get Holdings
     *
     * Get array of all resources held by a Holding Institution
     *
     * @param string[] $input Input array from the Server object
     * @return string[] A response with an array of resource info from neo4j
     */
    public function getHoldings(&$input) {
        if (!isset($input["constellationid"])) {
            $response = ["result" => "failure",
                         "error" => "Must provide a constellation id"
                        ];
            return $response;
        }

        $this->logger->debug("Retrieving holdings from Neo4J");

        $icid = $input["constellationid"];
        $resources = $this->neo4J->getHoldings($icid);

        $response["resources"] = $resources;
        $response["result"] = "success";

        return $response;
    }

    /**
     * Get Shared Resources
     *
     * Get array of all resources held by a Holding Institution
     *
     * @param string[] $input Input array from the Server object
     * @return string[] The response to send to the client
     */
    public function getSharedResources(&$input) {
        if (!isset($input["icid1"], $input["icid2"])) {
            $response = ["result" => "failure",
                         "error" => "Must provide constellation ids"
                        ];
            throw new \snac\exceptions\SNACInputException("Must provide constellation ids", 400);
            return $response;
        }

        $icid1 = $this->cStore->getCurrentIDsForID($input["icid1"])[0] ?? null;
        $icid2 = $this->cStore->getCurrentIDsForID($input["icid2"])[0] ?? null;


        $this->logger->debug("Retrieving shared resources from Neo4J");

        $resources = $this->neo4J->getSharedResources($icid1, $icid2);

        $response["resources"] = $resources;
        $response["result"] = "success";

        return $response;
    }

    /**
     * Record Analytics
     *
     * Record outgoing link traffic hit
     *
     * @param string[] $input Input array from the Server object
     */
    public function recordAnalytics($input) {
        $this->cStore->recordAnalytics($input["icid"], $input["url"], $input["repo_ic_id"]);
    }

    /**
     * Read Analytics by Domain
     *
     * Read outgoing link traffic
     *
     * @param string[] $input Input array from the Server object
     */
    public function readAnalytics($input) {
        if ($input["domain"]) {
            $analyticsName = $input["domain"];
            $visits = $this->cStore->readAnalyticsByDomain($input["domain"]) ?? "";

        } elseif ($input["repo_ic_id"]) {
            $analyticsName = $input["name"];
            $repoICID = $input["repo_ic_id"];
            $visits = $this->cStore->readAnalyticsByRepo($repoICID);
        }
        if (!isset($visits)) {
            return ["result" => "failure"];
        }
            $trafficData = ["result" => "success"];
            $trafficData["analytics_name"] = $analyticsName;
            $trafficData["dates"]  = json_encode($visits[0]);
            $trafficData["counts"] = json_encode($visits[1]);
            $trafficData["total"] = json_encode($visits[2]["Total"]);
        return $trafficData;
    }

    /**
     * Get NARA edit counts
     *
     * Get NARA edits
     *
     * @param string[] $input Input array from the Server object
     */
    public function readNaraReport() {
        $naraStats = $this->cStore->readNaraReport();

        if (!isset($naraStats)) {
            return ["result" => "failure"];
        }
        $naraStats["result"] = "success";
        return $naraStats;
    }
}
