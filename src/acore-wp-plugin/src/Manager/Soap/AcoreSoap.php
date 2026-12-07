<?php

namespace ACore\Manager\Soap;


class AcoreSoap
{

    private $params = null;

    private $lastError = null;

    public function configure($params)
    {
        $this->params = $params;
    }

    public function isConfigured()
    {
        return $this->params != null;
    }

    /**
     * The exception the last executeCommand() call caught and returned as its message, or null if the server
     * replied normally. Lets callers tell a server reply from a transport or SOAP fault.
     *
     * @return \Exception|null
     */
    public function getLastError()
    {
        return $this->lastError;
    }

    /**
     * $isSuccess (optional): function ($reply) telling whether the command's reply means it worked, for the SOAP log's
     * success column. Without it any reply counts as a success; a SOAP error is always a failure.
     */
    public function executeCommand($command, $logCommand = false, $orderId = null, ?callable $isSuccess = null)
    {
        $this->lastError = null;
        if (!$this->params) {
            throw new \Exception("Soap service is not configured, please use configure() function before!");
        }

        $soap = new \SoapClient(null, array(
            'location' => $this->params["protocol"] . '://' . $this->params["host"] . ':' . $this->params["port"] . '/',
            'uri' => 'urn:AC',
            'style' => SOAP_RPC,
            'login' => $this->params["user"],
            'password' => $this->params["pass"],
            'trace' => 1,
            'keep_alive' => false //php 5.4 only
        ));
        global $wpdb;
        $userId = null;
        if ($logCommand) {
            $user = wp_get_current_user();
            $userId = $user->ID;
            if (!$orderId) {
                $orderId = "NULL";
            }
            $soapLogsTableName = $wpdb->prefix . ACORE_SOAP_LOGS_TABLENAME;
            $query = "INSERT INTO `$soapLogsTableName` (`user_id`, `command`, `success`, `result`, `order_id`, `executed_at`)
            VALUES ($userId, %s, %d, %s, $orderId, NOW())";
        }

        try {
            $result = $soap->executeCommand(new \SoapParam($command, 'command'));
        } catch (\Exception $e) {
            $this->lastError = $e;
            if ($logCommand) {
                $wpdb->query(
                    $wpdb->prepare($query, [$command, 0, $e->getMessage()])
                );
            }
            return $e->getMessage();
        }

        if ($logCommand) {
            // the command already ran: a throwing classifier only marks the log row as failed, the reply is kept
            try {
                $success = $isSuccess === null || $isSuccess($result);
            } catch (\Throwable $e) {
                $success = false;
            }
            $wpdb->query(
                $wpdb->prepare($query, [$command, $success ? 1 : 0, $result])
            );
        }
        return $result;
    }
}
