<?php
require_once(dirname(__FILE__) . "/MixpanelBaseProducer.php");
require_once(dirname(__FILE__) . "/MixpanelPeople.php");
require_once(dirname(__FILE__) . "/../ConsumerStrategies/CurlConsumer.php");

// Guard against a second copy of the SDK (e.g. bundled by another plugin) being loaded.
if (!class_exists('Producers_MixpanelEvents', false)) {

/**
 * Provides an API to track events on Mixpanel
 */
class Producers_MixpanelEvents extends Producers_MixpanelBaseProducer {

    /**
     * An array of properties to attach to every tracked event
     * @var array
     */
    private $_super_properties = array("mp_lib" => "php");


    /**
     * The identity set by identifyWithIdentity(), applied to every event that does not pass its own
     * @var MixpanelIdentity|null
     */
    private $_identity = null;


    /**
     * Track an event defined by $event associated with metadata defined by $properties
     *
     * Pass a MixpanelIdentity as an optional third argument, track($event, $properties, $identity), to say who
     * the event belongs to, for this event only. It is read with func_get_arg() rather than declared, so
     * subclasses that override track($event, $properties) stay compatible; trackWithIdentity() is the same call
     * with the identity declared, for static analysers and IDEs.
     *
     * When an identity applies, either that third argument or one set with identifyWithIdentity(), its keys
     * (distinct_id, $user_id, $company_id) are written after $properties and replace any values for the
     * same keys; other properties are kept. Identity keys from super properties are not used, so an identity with
     * no distinct id sends no distinct_id. On a hierarchical groups project the identity's $user_id and $company_id
     * are sent as strings.
     *
     * On a hierarchical groups project, a distinct_id of the form $company:{company}|$user:{user} (in $properties or
     * set by identify()) must agree with any $company_id or $user_id property, since Mixpanel would otherwise keep
     * the property and drop the other part of the id.
     * @param string $event
     * @param array $properties
     * @throws InvalidArgumentException if the identity does not fit this project, or on a hierarchical groups
     * project if a combined distinct_id names a company or user that is empty or only whitespace, or one that
     * differs from the $company_id or $user_id property or from the identity's own company_id or user_id
     */
    public function track($event, $properties = array()) {
        $identity = func_num_args() > 2 ? func_get_arg(2) : null;
        // Without hierarchical groups, track($event, $properties) ignored any extra argument; keep that.
        if ($identity !== null && !($identity instanceof MixpanelIdentity) && !$this->_isHierarchical()) {
            $identity = null;
        }
        $this->_track($event, $properties, $identity);
    }


    /**
     * Track an event defined by $event, with metadata defined by $properties, for the given MixpanelIdentity.
     *
     * The same as track($event, $properties, $identity), with the identity declared as a typed parameter so static
     * analysers and IDEs see it. The identity's keys replace any values for the same keys in $properties, for this
     * event only.
     * @param string $event
     * @param array $properties
     * @param MixpanelIdentity $identity who the event belongs to
     * @throws InvalidArgumentException if the identity does not fit this project, or on a hierarchical groups
     * project if its distinct_id names a company or user that differs from its own company_id or user_id
     */
    public function trackWithIdentity($event, $properties, MixpanelIdentity $identity) {
        $this->_track($event, $properties, $identity);
    }


    /**
     * Shared by track() and trackWithIdentity(), so a subclass overriding track($event, $properties) can't drop
     * the identity passed to trackWithIdentity().
     * @param string $event
     * @param array $properties
     * @param MixpanelIdentity|null $identity the identity for this event, or null to use identify()'s
     */
    private function _track($event, $properties, $identity) {
        if ($identity !== null) {
            $this->_requireIdentityMatchesProject($identity);
            $this->_requireIdentityDistinctIdAgrees($identity);
        } else {
            $identity = $this->_identity;
        }

        // if no token is passed in, use current token
        if (!isset($properties["token"])) $properties['token'] = $this->_token;

        // if no time is passed in, use the current time
        if (!isset($properties["time"])) $properties['time'] = microtime(true);

        $params['event'] = $event;
        if ($identity === null) {
            $params['properties'] = array_merge($this->_super_properties, $properties);
            if ($this->_isHierarchical()) {
                self::_requireCombinedDistinctIdMatches($params['properties']);
            }
        } else {
            $super_properties = $this->_super_properties;
            foreach (MixpanelIdentity::propertyNames() as $property) {
                unset($super_properties[$property]);
            }
            // Mixpanel does not store integer ids consistently, so an identity's ids are always sent as strings
            $identity_properties = array_map('strval', $identity->toProperties());
            $params['properties'] = array_merge($super_properties, $properties, $identity_properties);
        }

        $this->enqueue($params);
    }


    /**
     * On a hierarchical groups project Mixpanel resolves an event from its $company_id and $user_id properties
     * before its distinct_id, so a combined distinct_id that disagrees with them silently loses its user.
     * @param array $properties the event's properties, including super properties
     * @throws InvalidArgumentException if a combined distinct_id names a company or user that is empty or only
     * whitespace, or one that differs from the $company_id or $user_id property
     */
    private static function _requireCombinedDistinctIdMatches($properties) {
        if (!isset($properties['distinct_id'])) {
            return;
        }
        self::_requireCombinedDistinctIdAgrees($properties['distinct_id'],
            '$company_id', isset($properties['$company_id']) ? $properties['$company_id'] : null,
            '$user_id', isset($properties['$user_id']) ? $properties['$user_id'] : null);
    }


    /**
     * Register a property to be sent with every event. If the property has already been registered, it will be
     * overwritten.
     * @param string $property
     * @param mixed $value
     */
    public function register($property, $value) {
        $this->_super_properties[$property] = $value;
    }


    /**
     * Register multiple properties to be sent with every event. If any of the properties have already been registered,
     * they will be overwritten.
     * @param array $props_and_vals
     */
    public function registerAll($props_and_vals = array()) {
        foreach($props_and_vals as $property => $value) {
            $this->register($property, $value);
        }
    }


    /**
     * Register a property to be sent with every event. If the property has already been registered, it will NOT be
     * overwritten.
     * @param $property
     * @param $value
     */
    public function registerOnce($property, $value) {
        if (!isset($this->_super_properties[$property])) {
            $this->register($property, $value);
        }
    }


    /**
     * Register multiple properties to be sent with every event. If any of the properties have already been registered,
     * they will NOT be overwritten.
     * @param array $props_and_vals
     */
    public function registerAllOnce($props_and_vals = array()) {
        foreach($props_and_vals as $property => $value) {
            if (!isset($this->_super_properties[$property])) {
                $this->register($property, $value);
            }
        }
    }


    /**
     * Un-register an property to be sent with every event.
     * @param string $property
     */
    public function unregister($property) {
        unset($this->_super_properties[$property]);
    }


    /**
     * Un-register a list of properties to be sent with every event.
     * @param array $properties
     */
    public function unregisterAll($properties) {
        foreach($properties as $property) {
            $this->unregister($property);
        }
    }


    /**
     * Get a property that is set to be sent with every event
     * @param string $property
     * @return mixed
     */
    public function getProperty($property) {
        return isset($this->_super_properties[$property]) ? $this->_super_properties[$property] : null;
    }


    /**
     * Identify the user you want to associate to tracked events. The $anon_id must be UUID v4 format (optionally with the
     * prefix '$device:') and not already merged to an $identified_id. All identify calls with a new and valid $anon_id will
     * trigger a track $identify event, and merge to the $identified_id.
     *
     * Identifying with a user id clears an identity set with identifyWithIdentity().
     * @param string|int $user_id
     * @param string|int $anon_id [optional]
     * @throws InvalidArgumentException if $user_id is a MixpanelIdentity: use identifyWithIdentity()
     * @throws BadMethodCallException on a hierarchical groups project, for a user id with an $anon_id: merging users
     *     is not supported there
     */
    public function identify($user_id, $anon_id = null) {
        if ($user_id instanceof MixpanelIdentity) {
            throw new InvalidArgumentException("identify() takes a user id. Use identifyWithIdentity(" . $user_id
                . ") to identify with a MixpanelIdentity");
        }
        if ($this->_isHierarchical() && !empty($anon_id)) {
            throw new BadMethodCallException("identify with an anon_id merges users, which hierarchical groups "
                . "projects do not support: they identify a user by company and user id. Use "
                . "identifyWithIdentity(new MixpanelIdentity(array('user_id' => ..., 'company_id' => ...))) "
                . "instead. Nothing sent");
        }
        $this->_identity = null;
        $this->register("distinct_id", $user_id);

        $UUIDv4 = '/^(\$device:)?[a-zA-Z0-9]*-[a-zA-Z0-9]*-[a-zA-Z0-9]*-[a-zA-Z0-9]*-[a-zA-Z0-9]*$/i';
        if (!empty($anon_id)) {
            if (preg_match($UUIDv4, $anon_id) !== 1) {
                /* not a valid uuid */
                error_log("Running Identify method (identified_id: $user_id, anon_id: $anon_id) failed, anon_id not in UUID v4 format");
            } else {
                $this->track('$identify', array(
                    '$identified_id' => $user_id,
                    '$anon_id'       => $anon_id
                ));
            }
        }
    }


    /**
     * Identify who every later event belongs to with a MixpanelIdentity, in place of any identity set earlier. Its
     * ids are added to every later event that does not pass its own identity. Identifying with a user id afterwards
     * clears it.
     * @param MixpanelIdentity $identity
     * @throws InvalidArgumentException if the identity does not fit this project, or on a hierarchical groups project
     * has a combined distinct_id naming a company or user that is empty or only whitespace, or one that differs from
     * the identity's own company_id or user_id
     */
    public function identifyWithIdentity(MixpanelIdentity $identity) {
        $this->_requireIdentityMatchesProject($identity);
        $this->_requireIdentityDistinctIdAgrees($identity);
        // drop identity keys left by an earlier identify so they cannot leak into this identity's events
        $this->unregisterAll(MixpanelIdentity::propertyNames());
        $this->_identity = $identity;
    }


    /**
     * Returns the identity set by identifyWithIdentity(), or null if there is none
     * @return MixpanelIdentity|null
     */
    public function getIdentity() {
        return $this->_identity;
    }


    /**
     * An alias to be merged with the distinct_id. Each alias can only map to one distinct_id.
     * This is helpful when you want to associate a generated id (such as a session id) to a user id or username.
     *
     * Because aliasing can be extremely vulnerable to race conditions and ordering issues, we'll make a synchronous
     * call directly to Mixpanel when this method is called. If it fails we'll throw an Exception as subsequent
     * events are likely to be incorrectly tracked.
     * @param string|int $distinct_id
     * @param string|int $alias
     * @return array $msg
     * @throws Exception
     * @throws BadMethodCallException on a hierarchical groups project
     */
    public function createAlias($distinct_id, $alias) {
        if ($this->_isHierarchical()) {
            throw new BadMethodCallException("createAlias is not supported for hierarchical groups projects, which "
                . "identify a user by company and user id. Track with a MixpanelIdentity with a user_id and "
                . "company_id instead.");
        }
        $msg = array(
            "event"         => '$create_alias',
            "properties"    =>  array("distinct_id" => $distinct_id, "alias" => $alias, "token" => $this->_token)
        );

        // Save the current fork/async options
        $old_fork = isset($this->_options['fork']) ? $this->_options['fork'] : false;
        $old_async = isset($this->_options['async']) ? $this->_options['async'] : false;

        // Override fork/async to make the new consumer synchronous
        $this->_options['fork'] = false;
        $this->_options['async'] = false;

        // The name is ambiguous, but this creates a new consumer with current $this->_options
        $consumer = $this->_getConsumer();
        $success = $consumer->persist(array($msg));

        // Restore the original fork/async settings
        $this->_options['fork'] = $old_fork;
        $this->_options['async'] = $old_async;

        if (!$success) {
            error_log("Creating Mixpanel Alias (distinct id: $distinct_id, alias: $alias) failed");
            throw new Exception("Tried to create an alias but the call was not successful");
        } else {
            return $msg;
        }
    }


    /**
     * Returns the "events" endpoint
     * @return string
     */
    function _getEndpoint() {
        return $this->_options['events_endpoint'];
    }
}

}
