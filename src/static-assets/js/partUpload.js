/**
 * Sends files that are too large for one request through the server in parts (api/s3files/partUploadStart.php,
 * partUpload.php and partUploadFinish.php), for the uploader in assets/templates/uppy.twig. A part that doesn't arrive is
 * sent again, and an upload that was interrupted carries on from where it stopped when the same file is added again.
 *
 * uppy: the uploader, and plugin: the one of its plugins that uploads files, which still sends the smaller ones, and
 * those that go straight to a bucket. api: the address of the endpoints. singleBytes: the largest file it sends whole.
 */
function sendLargeFilesInParts(uppy, plugin, api, singleBytes) {
    var TRIES = 6; // For each request, waiting 1, 2, 4, 8 and 16 seconds in between
    var sendWhole = plugin.handleUpload;
    uppy.removeUploader(sendWhole);
    uppy.addUploader(function (fileIDs) {
        var whole = [], large = [];
        fileIDs.forEach(function (id) {
            var file = uppy.getFile(id);
            if (file) (file.size > singleBytes ? large : whole).push(id);
        });
        // One large file at a time, alongside the smaller ones
        var parts = large.reduce(function (previous, id) {
            return previous.then(function () { return uppy.getFile(id) ? send(id) : null; });
        }, Promise.resolve());
        return Promise.all([whole.length ? sendWhole(whole) : null, parts]);
    });

    function wait(milliseconds) {
        return new Promise(function (resolve) { setTimeout(resolve, milliseconds); });
    }

    function send(id) {
        var file = uppy.getFile(id), size = file.data.size, request = null, cancelled = false;
        var cancel = function () { cancelled = true; if (request) request.abort(); };
        var removed = function (gone) { if (gone.id === id) cancel(); };
        uppy.on('file-removed', removed);
        uppy.on('cancel-all', cancel);

        /** One request. Resolves to its response, and rejects with an error whose "final" is true if there's no use trying again */
        function post(endpoint, fields, onProgress) {
            return new Promise(function (resolve, reject) {
                var fail = function (message, final) { var error = new Error(message); error.final = final; reject(error); };
                if (cancelled) return fail('Cancelled', true);
                var body = new FormData();
                Object.keys(fields).forEach(function (name) { body.append(name, fields[name]); });
                request = new XMLHttpRequest();
                request.open('POST', api + endpoint);
                if (onProgress) request.upload.onprogress = function (event) { onProgress(event.loaded); };
                request.onload = function () {
                    var answer = null;
                    try { answer = JSON.parse(request.responseText); } catch (error) { /* An error page */ }
                    if (answer && answer.result) resolve(answer.response);
                    else if (answer && answer.error) fail(answer.error.message || 'The server refused the file', ['PART-ERROR', 'STORE-ERROR'].indexOf(answer.error.code) === -1);
                    else if (request.status === 413) fail('The server, or a proxy in front of it, refuses requests this large', true);
                    else fail('The server answered with an error', false);
                };
                request.onerror = function () { fail("The server couldn't be reached", false); };
                request.onabort = function () { fail('Cancelled', true); };
                request.send(body);
            });
        }
        function persist(endpoint, fields, onProgress, tried) {
            tried = tried || 1;
            return post(endpoint, fields, onProgress).catch(function (error) {
                if (error.final || cancelled || tried >= TRIES) throw error;
                return wait(1000 * Math.pow(2, tried - 1)).then(function () { return persist(endpoint, fields, onProgress, tried + 1); });
            });
        }
        function progress(bytes) {
            if (uppy.getFile(id)) uppy.emit('upload-progress', uppy.getFile(id), {uploader: plugin, bytesUploaded: Math.min(bytes, size), bytesTotal: size});
        }

        function sendParts(upload, part, from) {
            progress(from);
            if (from >= size) return finish(upload, part);
            return persist('partUpload.php', {upload: upload, offset: from, part: file.data.slice(from, from + part)}, function (sent) { progress(from + sent); }).then(function (answer) {
                if (answer.busy) return wait(1000).then(function () { return sendParts(upload, part, from); });
                return sendParts(upload, part, answer.received);
            });
        }
        function finish(upload, part) {
            return persist('partUploadFinish.php', {upload: upload}).then(function (answer) {
                if (answer.busy) return wait(2000).then(function () { return finish(upload, part); });
                return answer.received === undefined ? answer : sendParts(upload, part, answer.received);
            });
        }

        var name = file.meta.filename || file.data.name || file.name;
        return persist('partUploadStart.php', {
            name: name, size: size, modified: file.data.lastModified || '',
            typeid: file.meta.typeid, subtype: file.meta.subtype, typename: file.meta.typename, public: file.meta.public
        }).then(function (answer) {
            if (answer.direct) return sendWhole([id]);
            uppy.emit('upload-started', uppy.getFile(id));
            return sendParts(answer.upload, answer.part, answer.received).then(function (recorded) {
                uppy.emit('upload-success', uppy.getFile(id), {status: 200, sentInParts: true, body: {result: true, response: recorded}, uploadURL: recorded.url});
            });
        }).catch(function (error) {
            if (!cancelled && uppy.getFile(id)) uppy.emit('upload-error', uppy.getFile(id), error);
        }).then(function () {
            uppy.off('file-removed', removed);
            uppy.off('cancel-all', cancel);
        });
    }
}
