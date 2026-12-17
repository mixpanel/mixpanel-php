<?php
require_once(dirname(__FILE__) . "/MixpanelBaseProducer.php");

// Guard against a second copy of the SDK (e.g. bundled by another plugin) being loaded.
if (!class_exists('Producers_MixpanelGroups', false)) {

/**
 * Provides an API to create/update group profiles on Mixpanel
 */
class Producers_MixpanelGroups extends Producers_MixpanelBaseProducer {

    /**
     * The group key a hierarchical groups user profile is sent under
     * @internal Used by the people producer.
     */
    const USER_GROUP_KEY = '$user_id';


    /**
     * The operations /groups supports
     * @var array
     */
    private static $_operations = array('$set', '$set_once', '$unset', '$union', '$remove', '$delete');

    /**
     * The $-prefixed top-level keys of a /groups message that are not operations
     * @var array
     */
    private static $_non_operation_keys = array('$token', '$distinct_id', '$group_key', '$group_id', '$company_id',
        '$time', '$ip', '$ignore_time', '$ignore_alias', '$mp_metadata', '$latitude', '$longitude');


    /**
     * Checks the modifiers given on a hierarchical groups group profile update, and returns them with the
     * $company_id as a string
     * @param string|int $group_key
     * @param string|int $group_id
     * @param array $modifiers
     * @return array
     * @throws LogicException when the modifiers have no $company_id
     * @throws InvalidArgumentException when $company_id is not a string or int, is only whitespace, contains "|" or
     * differs from the $group_id of a '$company_id' group (the top-level $company_id would win, updating that
     * company's profile), when $token, $group_key or $group_id differ from the call's, or for a key /groups rejects
     * or an operation key
     * @throws BadMethodCallException for an operation /groups lacks
     */
    private function _requireValidModifiers($group_key, $group_id, $modifiers) {
        foreach ($modifiers as $key => $value) {
            if ($key === '$distinct_id' || $key === '$ignore_alias') {
                throw new InvalidArgumentException("A $key modifier is not supported on hierarchical groups profile "
                    . "updates, which /groups rejects. Nothing sent");
            }
            if (in_array($key, self::$_operations, true)) {
                throw new InvalidArgumentException("$key is an operation and cannot be given as a modifier: a group "
                    . "profile update carries the one operation of the method called. Nothing sent");
            }
            if (is_string($key) && strpos($key, '$') === 0 && !in_array($key, self::$_operations, true)
                && !in_array($key, self::$_non_operation_keys, true)) {
                throw new BadMethodCallException("$key is not supported for group profiles on hierarchical groups "
                    . "projects. Supported operations are " . implode(", ", self::$_operations) . ". Nothing sent");
            }
        }
        $expected = array('$token' => $this->_token, '$group_key' => $group_key, '$group_id' => $group_id);
        foreach ($expected as $key => $value) {
            if (array_key_exists($key, $modifiers) && $modifiers[$key] !== $value) {
                throw new InvalidArgumentException("$key modifier does not match the call's $key, and would send "
                    . "the update to a different profile. Nothing sent");
            }
        }
        $company_id = isset($modifiers['$company_id']) ? $modifiers['$company_id'] : null;
        if ($company_id === null || $company_id === "") {
            throw new LogicException("Group profile updates for hierarchical groups projects require a company. "
                . "Pass it as a \$company_id modifier, e.g. "
                . "\$mp->group->set(\$group_key, \$group_id, \$props, false, array('\$company_id' => \$company_id)). "
                . "Nothing to send for group $group_key=$group_id");
        }
        if (!is_string($company_id) && !is_int($company_id)) {
            throw new InvalidArgumentException("The \$company_id modifier must be a string or int. Nothing sent");
        }
        if (MixpanelIdentity::isBlank($company_id)) {
            throw new InvalidArgumentException("The \$company_id modifier must not be only whitespace. Nothing sent");
        }
        self::_requireNoSeparator('company_id', $company_id);
        if ($group_key === '$company_id' && (string) $group_id !== (string) $company_id) {
            throw new InvalidArgumentException("Group \$company_id=$group_id does not match company "
                . "{$company_id}. A company profile is updated with the company as both the group id and the "
                . "\$company_id modifier. Nothing sent");
        }
        // hierarchical groups projects read it only as a string
        $modifiers['$company_id'] = (string) $company_id;
        return $modifiers;
    }


    /**
     * Internal method to prepare a message given the message data
     * @param $group_key
     * @param $group_id
     * @param $operation
     * @param $value
     * @param boolean $ignore_time If the $ignore_time property is true, Mixpanel will not automatically update the "Last Seen" property of the group Profile. Otherwise, Mixpanel will add a "Last Seen" property associated with the current time
     * @param array|null $modifiers extra top-level keys of the message on a hierarchical groups project; ignored
     * on other projects
     * @return array
     * @throws LogicException for hierarchical groups projects when the modifiers have no $company_id
     * @throws InvalidArgumentException for hierarchical groups projects when $modifiers is not an array or a
     * modifier is not valid
     */
    private function _constructPayload($group_key, $group_id, $operation, $value, $ignore_time = false, $modifiers = array()) {
        if ($this->_isHierarchical()) {
            if ($modifiers === null) {
                $modifiers = array();
            }
            if (!is_array($modifiers)) {
                throw new InvalidArgumentException("modifiers must be an array");
            }
            $modifiers = $this->_requireValidModifiers($group_key, $group_id, $modifiers);
        } else {
            // Without hierarchical groups, these methods ignored any extra argument; keep that.
            $modifiers = array();
        }
        $payload = array(
            '$token' => $this->_token,
            '$group_key' => $group_key,
            '$group_id' => $group_id,
            '$time' => microtime(true),
            $operation => $value
        );
        if ($ignore_time === true) $payload['$ignore_time'] = true;
        // modifiers are top-level keys, not part of the operation payload
        foreach ($modifiers as $key => $modifier) {
            $payload[$key] = $modifier;
        }
        return $payload;
    }

    /**
     * Set properties on a group profile. If the group profile does not exist, it creates it with these properties.
     * If it does exist, it sets the properties to these values, overwriting existing values.
     * @param string|int $group_key the group_key used for groups in Project Settings
     * @param string|int $group_id the group id used for the group profile
     * @param array $props associative array of properties to set on the group profile
     * @param boolean $ignore_time If the $ignore_time property is true, Mixpanel will not automatically update the "Last Seen" property of the group profile. Otherwise, Mixpanel will add a "Last Seen" property associated with the current time
     * @param array $modifiers optional last argument: extra top-level keys of the message. Hierarchical groups projects require a $company_id modifier, array('$company_id' => $company_id), on every group profile update; other projects ignore this argument, as they always have. It is read with func_get_arg() rather than declared, so the signature stays compatible with existing subclasses
     * @throws LogicException on a hierarchical groups project, if the modifiers have no $company_id
     * @throws InvalidArgumentException on a hierarchical groups project, if $company_id is not a string or int, is only whitespace, contains "|" or differs from the $group_id of a '$company_id' group, or if another modifier is one /groups rejects or names a different profile
     */
    public function set($group_key, $group_id, $props, $ignore_time = false) {
        $modifiers = func_num_args() > 4 ? func_get_arg(4) : array();
        $payload = $this->_constructPayload($group_key, $group_id, '$set', $props, $ignore_time, $modifiers);
        $this->enqueue($payload);
    }

    /**
     * Set properties on a group profile. If the Group profile does not exist, it creates it with these properties.
     * If it does exist, it sets the properties to these values but WILL NOT overwrite existing values.
     * @param string|int $group_key the group_key used for groups in Project Settings
     * @param string|int $group_id the group id used for the group profile
     * @param array $props associative array of properties to set on the group profile
     * @param boolean $ignore_time If the $ignore_time property is true, Mixpanel will not automatically update the "Last Seen" property of the group profile. Otherwise, Mixpanel will add a "Last Seen" property associated with the current time
     * @param array $modifiers optional last argument: extra top-level keys of the message. Hierarchical groups projects require a $company_id modifier, array('$company_id' => $company_id), on every group profile update; other projects ignore this argument, as they always have. It is read with func_get_arg() rather than declared, so the signature stays compatible with existing subclasses
     * @throws LogicException on a hierarchical groups project, if the modifiers have no $company_id
     * @throws InvalidArgumentException on a hierarchical groups project, if $company_id is not a string or int, is only whitespace, contains "|" or differs from the $group_id of a '$company_id' group, or if another modifier is one /groups rejects or names a different profile
     */
    public function setOnce($group_key, $group_id, $props, $ignore_time = false) {
        $modifiers = func_num_args() > 4 ? func_get_arg(4) : array();
        $payload = $this->_constructPayload($group_key, $group_id, '$set_once', $props, $ignore_time, $modifiers);
        $this->enqueue($payload);
    }

    /**
     * Remove values from list properties on a group profile. If the group does not exist, it creates it
     * with no properties. If it does exist, it removes each given value from the list property it is keyed by.
     * @param string|int $group_key the group_key used for groups in Project Settings
     * @param string|int $group_id the group id used for the group profile
     * @param array $props associative array of list property names to the value to remove from each
     * @param boolean $ignore_time If the $ignore_time property is true, Mixpanel will not automatically update the "Last Seen" property of the group profile. Otherwise, Mixpanel will add a "Last Seen" property associated with the current time
     * @param array $modifiers optional last argument: extra top-level keys of the message. Hierarchical groups projects require a $company_id modifier, array('$company_id' => $company_id), on every group profile update; other projects ignore this argument, as they always have. It is read with func_get_arg() rather than declared, so the signature stays compatible with existing subclasses
     * @throws LogicException on a hierarchical groups project, if the modifiers have no $company_id
     * @throws InvalidArgumentException on a hierarchical groups project, if $company_id is not a string or int, is only whitespace, contains "|" or differs from the $group_id of a '$company_id' group, or if another modifier is one /groups rejects or names a different profile
     */
    public function remove($group_key, $group_id, $props, $ignore_time = false) {
        $modifiers = func_num_args() > 4 ? func_get_arg(4) : array();
        $payload = $this->_constructPayload($group_key, $group_id, '$remove', $props, $ignore_time, $modifiers);
        $this->enqueue($payload);
    }

    /**
     * Adds $val to a list located at $prop. If the property does not exist, it will be created. If $val is a string
     * and the list is empty or does not exist, a new list with one value will be created.
     * @param string|int $group_key the group_key used for groups in Project Settings
     * @param string|int $group_id the group id used for the group profile
     * @param string $prop the property that holds the list
     * @param string|array $val items to add to the list
     * @param boolean $ignore_time If the $ignore_time property is true, Mixpanel will not automatically update the "Last Seen" property of the group profile. Otherwise, Mixpanel will add a "Last Seen" property associated with the current time
     * @param array $modifiers optional last argument: extra top-level keys of the message. Hierarchical groups projects require a $company_id modifier, array('$company_id' => $company_id), on every group profile update; other projects ignore this argument, as they always have. It is read with func_get_arg() rather than declared, so the signature stays compatible with existing subclasses
     * @throws LogicException on a hierarchical groups project, if the modifiers have no $company_id
     * @throws InvalidArgumentException on a hierarchical groups project, if $company_id is not a string or int, is only whitespace, contains "|" or differs from the $group_id of a '$company_id' group, or if another modifier is one /groups rejects or names a different profile
     */
    public function union($group_key, $group_id, $prop, $val, $ignore_time = false) {
        $modifiers = func_num_args() > 5 ? func_get_arg(5) : array();
        $payload = $this->_constructPayload($group_key, $group_id, '$union', array("$prop" => $val), $ignore_time, $modifiers);
        $this->enqueue($payload);
    }

    /**
     * Delete this group profile from Mixpanel
     * @param string|int $group_key the group_key used for groups in Project Settings
     * @param string|int $group_id the group id used for the group profile
     * @param boolean $ignore_time If the $ignore_time property is true, Mixpanel will not automatically update the "Last Seen" property of the profile. Otherwise, Mixpanel will add a "Last Seen" property associated with the current time
     * @param array $modifiers optional last argument: extra top-level keys of the message. Hierarchical groups projects require a $company_id modifier, array('$company_id' => $company_id), on every group profile update; other projects ignore this argument, as they always have. It is read with func_get_arg() rather than declared, so the signature stays compatible with existing subclasses
     * @throws LogicException on a hierarchical groups project, if the modifiers have no $company_id
     * @throws InvalidArgumentException on a hierarchical groups project, if $company_id is not a string or int, is only whitespace, contains "|" or differs from the $group_id of a '$company_id' group, or if another modifier is one /groups rejects or names a different profile
     */
    public function deleteGroup($group_key, $group_id, $ignore_time = false) {
        $modifiers = func_num_args() > 3 ? func_get_arg(3) : array();
        $payload = $this->_constructPayload($group_key, $group_id, '$delete', "", $ignore_time, $modifiers);
        $this->enqueue($payload);
    }

    /**
     * Removes the queued user profile updates (group key $user_id) without persisting them, and keeps every other
     * group profile update
     * @internal Used by the people producer's reset() on a hierarchical groups project.
     */
    public function resetUserProfileUpdates() {
        $this->_removeQueuedWithGroupKey(self::USER_GROUP_KEY);
    }


    /**
     * Returns the "groups" endpoint
     * @return string
     */
    function _getEndpoint() {
        return $this->_options['groups_endpoint'];
    }

}

}
