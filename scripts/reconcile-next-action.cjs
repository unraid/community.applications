// Reconcile the event with the newest merge while queued maintenance waits.
module.exports = function reconcileNextAction(eventAction, eventSha, currentAction, currentSha) {
  return {
    packageSha: currentAction === 'package' ? currentSha :
      eventAction === 'package' ? eventSha : '',
    promote: currentAction === 'promotion' || eventAction === 'promotion',
  };
};
