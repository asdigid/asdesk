const admin = new Mongo('mongodb://127.0.0.1:27017/?directConnection=true&serverSelectionTimeoutMS=2000').getDB('admin');
const registry = admin.getSiblingDB('asdig_management').getCollection('managed_databases');
const target = admin.getSiblingDB(input.database || 'admin');
const owner = input.account;
const operation = input.operation;
const marker = 'asdig_database_marker';

function refuse(message) {
    print('ASDIG:' + JSON.stringify({error: message}));
    quit(2);
}

function command(database, request) {
    const result = database.runCommand(request);
    if (result.ok !== 1) throw Error('Command failed');
    return result;
}

function authenticate(credentials) {
    admin.auth(credentials.username, credentials.password);
    const status = command(admin, {connectionStatus: 1}).authInfo;
    if (!status.authenticatedUsers.some(user => user.user === credentials.username && user.db === 'admin')) {
        throw Error('Authentication failed');
    }
    const anonymous = new Mongo('mongodb://127.0.0.1:27017/?directConnection=true&serverSelectionTimeoutMS=2000').getDB('admin');
    try {
        if (anonymous.runCommand({listDatabases: 1, authorizedDatabases: false}).code === 13) return;
    } catch (error) {
        if (error.code === 13) return;
        throw error;
    }
    throw Error('Authorization is disabled');
}

function databases() {
    return command(admin, {listDatabases: 1, authorizedDatabases: false}).databases;
}

function users() {
    return command(admin, {usersInfo: {forAllDBs: true}}).users;
}

function markerId(database) {
    const result = database.runCommand({
        listCollections: 1,
        filter: {name: "asdig_database_marker"},
        nameOnly: false
    });
    const collection = result.cursor.firstBatch[0];
    if (!collection?.info?.uuid) return undefined;
    const binary = EJSON.serialize(collection.info.uuid).$binary;
    if (binary?.subType !== "04") return undefined;
    const hex = Buffer.from(binary.base64, "base64").toString("hex");
    if (hex.length !== 32) return undefined;
    return hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, "$1-$2-$3-$4-$5");
}

function managedDatabase() {
    const tracked = registry.findOne({_id: input.database});
    if (!tracked || tracked.account !== owner || tracked.marker !== markerId(target)) {
        refuse('This database is not verified as managed by the selected account.');
    }
    return tracked;
}

function accountUser(user) {
    return Boolean(user && user.db === 'admin' && user.user.startsWith(input.prefix)
        && user.customData?.asdigAccount === owner && user.customData?.asdigManaged === true
        && user.roles.every(role => ['read', 'readWrite'].includes(role.role) && role.db.startsWith(input.prefix)));
}

function managedUser() {
    const user = command(admin, {usersInfo: {user: input.user, db: 'admin'}}).users[0];
    if (!accountUser(user)) {
        refuse('This user is not verified as managed by the selected account.');
    }
    return user;
}

function deletionReady() {
    const tracked = managedDatabase();
    if (users().some(user => user.roles.some(role => role.db === input.database))) {
        refuse('Revoke database-specific roles before deleting this database.');
    }
    return tracked;
}

function browserDocument(value) {
    let document;
    try {
        document = EJSON.parse(value, {relaxed: false});
    } catch (_) {
        refuse('Enter a valid Extended JSON document.');
    }
    if (!document || Object.getPrototypeOf(document) !== Object.prototype) {
        refuse('Enter a JSON object.');
    }
    return document;
}

function browserOperation() {
    if (operation === 'browser-databases') {
        const matches = registry.find({account: owner, _id: {$regex: '^' + input.prefix}})
            .sort({_id: 1}).limit(201).toArray();
        const names = matches.slice(0, 200)
            .filter(entry => entry.marker && entry.marker === markerId(admin.getSiblingDB(entry._id)))
            .map(entry => entry._id);
        return {databases: names, limited: matches.length > 200};
    }

    managedDatabase();
    const user = command(admin, {usersInfo: {user: input.username, db: 'admin'}}).users[0];
    if (!accountUser(user)) refuse('This MongoDB login has no access to the selected database.');
    let role;
    for (const grant of user.roles) {
        if (grant.db === input.database) {
            role = grant.role;
            break;
        }
    }
    if (!role) refuse('This MongoDB login has no access to the selected database.');
    const write = ['browser-insert', 'browser-replace', 'browser-delete'].includes(operation);
    if (write && role !== 'readWrite') refuse('This MongoDB login has read-only access.');

    const connection = new Mongo('mongodb://127.0.0.1:27017/?directConnection=true&serverSelectionTimeoutMS=2000');
    try {
        connection.getDB('admin').auth(input.username, input.secret);
        const status = command(connection.getDB('admin'), {connectionStatus: 1}).authInfo;
        if (!status.authenticatedUsers.some(item => item.user === input.username && item.db === 'admin')) {
            throw Error('Authentication failed');
        }
    } catch (_) {
        refuse('The MongoDB login could not be verified.');
    }
    const database = connection.getDB(input.database);
    if (operation === 'browser-collections') {
        const names = database.getCollectionInfos({type: 'collection'}).map(info => info.name)
            .filter(name => name !== marker && !name.startsWith('system.')).sort();
        return {collections: names.slice(0, 200), limited: names.length > 200, canWrite: role === 'readWrite'};
    }

    if (input.collection === marker || input.collection.startsWith('system.')
        || !database.getCollectionInfos({name: input.collection, type: 'collection'}).length) {
        refuse('Choose an application collection.');
    }
    const collection = database.getCollection(input.collection);
    if (operation === 'browser-documents') {
        const filter = input.field ? {[input.field]: {$eq: input.value}} : {};
        const cursor = collection.find(filter).collation({locale: 'simple'}).sort({_id: 1}).skip((input.page - 1) * 10)
            .limit(11).batchSize(1).maxTimeMS(4000);
        const documents = [];
        let bytes = 0;
        while (documents.length < 10 && cursor.hasNext()) {
            const document = EJSON.stringify(cursor.next(), null, 0, {relaxed: false});
            const size = Buffer.byteLength(document, 'utf8');
            if (size > 60000 || bytes + size > 60000) {
                documents.push(null);
            } else {
                documents.push(document);
                bytes += size;
            }
        }
        return {documents, more: input.page < 500 && cursor.hasNext(), canWrite: role === 'readWrite'};
    }

    const options = {writeConcern: {w: 'majority', wtimeout: 4000}};
    if (operation === 'browser-insert') {
        collection.insertOne(browserDocument(input.document), options);
        return {message: 'Document inserted.'};
    }
    const original = browserDocument(input.original);
    if (!Object.hasOwn(original, '_id')) refuse('The original document must include its _id.');
    const filter = {_id: {$eq: original._id}, $expr: {$eq: ['$$ROOT', {$literal: original}]}};
    if (operation === 'browser-replace') {
        const document = browserDocument(input.document);
        if (!Object.hasOwn(document, '_id') || EJSON.stringify(document._id, null, 0, {relaxed: false})
            !== EJSON.stringify(original._id, null, 0, {relaxed: false})) {
            refuse('Keep the original _id when editing a document.');
        }
        if (collection.replaceOne(filter, document, {...options, collation: {locale: 'simple'}}).matchedCount !== 1) {
            refuse('The document changed. Refresh before editing it again.');
        }
        return {message: 'Document saved.'};
    }
    if (operation === 'browser-delete') {
        if (collection.deleteOne(filter, {...options, collation: {locale: 'simple'}}).deletedCount !== 1) {
            refuse('The document changed. Refresh before deleting it.');
        }
        return {message: 'Document deleted.'};
    }
    refuse('Unknown MongoDB browser operation.');
}

function execute() {
    authenticate(input.credentials);
    if (operation.startsWith('browser-')) return browserOperation();
    if (operation === 'connect') {
        const roles = ['userAdminAnyDatabase', 'readWriteAnyDatabase', 'dbAdminAnyDatabase', 'backup'].map(role => ({role, db: 'admin'}));
        const username = input.service.username;
        const existing = command(admin, {usersInfo: {user: username, db: 'admin'}}).users[0];
        if (existing && existing.customData?.asdigWorker !== true) refuse('The MongoDB worker username is already in use.');
        if (existing) {
            command(admin, {updateUser: username, pwd: input.service.password, roles});
        } else {
            command(admin, {createUser: username, pwd: input.service.password, roles, customData: {asdigWorker: true}});
        }
        return {message: 'MongoDB management connected.'};
    }
    if (operation === 'verify') {
        command(admin, {listDatabases: 1, authorizedDatabases: false, nameOnly: true});
        users();
        registry.findOne();
        return {};
    }
    if (operation === 'inventory') {
        const allUsers = users();
        if (input.tab === 'users') {
            return {rows: allUsers.map(user => ({
                name: user.user, auth_db: user.db,
                account_id: user.db === 'admin' && user.customData?.asdigManaged === true ? user.customData.asdigAccount : null,
                access: user.roles.map(role => role.db + ': ' + role.role),
            }))};
        }
        const tracked = new Map(registry.find().toArray().map(row => [row._id, row]));
        return {rows: databases().map(database => {
            const entry = tracked.get(database.name);
            const account = entry && entry.marker === markerId(admin.getSiblingDB(database.name)) ? entry.account : null;
            return {
                name: database.name, account_id: account, bytes_used: Number(database.sizeOnDisk),
                access: allUsers.flatMap(user => user.roles.filter(role => role.db === database.name)
                    .map(role => user.user + '@' + user.db + ': ' + role.role)),
            };
        })};
    }
    if (['create-database', 'create-database-with-user'].includes(operation)) {
        const createUser = operation === 'create-database-with-user';
        if (createUser && command(admin, {usersInfo: {user: input.database, db: 'admin'}}).users.length) {
            refuse('A MongoDB user with this name already exists. Choose another suffix or Database only.');
        }
        if (databases().some(database => database.name === input.database) || registry.findOne({_id: input.database})
            || users().some(user => user.roles.some(role => role.db === input.database))) {
            refuse('This database name is already in use or has existing grants.');
        }
        command(target, {create: marker, writeConcern: {w: 'majority'}});
        const id = markerId(target);
        if (!id) throw Error('Could not verify database');
        registry.insertOne({_id: input.database, account: owner, marker: id}, {writeConcern: {w: 'majority'}});
        if (!createUser) return {message: 'MongoDB database created.'};
        try {
            const result = command(admin, {
                createUser: input.database,
                pwd: input.password,
                roles: [{role: 'readWrite', db: input.database}],
                customData: {asdigManaged: true, asdigAccount: owner},
                writeConcern: {w: 'majority'},
            });
            if (result.writeConcernError) throw Error('Cannot confirm user write');
        } catch (_) {
            refuse('The database was created, but matching user creation could not be confirmed. Check Database Users before creating or granting access to that user.');
        }
        return {message: 'MongoDB database and matching user created with read/write access.'};
    }
    if (operation === 'create-user') {
        command(admin, {createUser: input.user, pwd: input.password, roles: [],
            customData: {asdigManaged: true, asdigAccount: owner}});
        return {message: 'MongoDB user created.'};
    }
    if (operation === 'database-user-options') {
        managedDatabase();
        return {choices: users().filter(accountUser).map(user => ({
            name: user.user,
            suffix: user.user.slice(input.prefix.length),
            role: user.roles.find(role => role.db === input.database)?.role ?? null,
        }))};
    }
    if (operation === 'user-database-options') {
        const user = managedUser();
        const present = new Set(databases().map(database => database.name));
        const tracked = registry.find({account: owner}).toArray();
        return {choices: tracked.filter(entry => entry._id.startsWith(input.prefix) && present.has(entry._id)
            && entry.marker === markerId(admin.getSiblingDB(entry._id))).map(entry => ({
            name: entry._id,
            suffix: entry._id.slice(input.prefix.length),
            role: user.roles.find(role => role.db === entry._id)?.role ?? null,
        }))};
    }
    if (operation === 'documents') {
        managedDatabase();
        if (input.collection === marker || input.collection.startsWith('system.')
            || !target.getCollectionInfos({name: input.collection, type: 'collection'}).length) {
            refuse('Choose an application collection.');
        }
        const cursor = target.getCollection(input.collection).find().limit(21).batchSize(1).maxTimeMS(4000);
        const documents = [];
        let remaining = 60000;
        while (documents.length < 20 && cursor.hasNext()) {
            const document = EJSON.stringify(cursor.next());
            if (document.length > remaining) return {documents, limited: true};
            remaining -= document.length;
            documents.push(document);
        }
        return {documents, limited: cursor.hasNext()};
    }
    if (operation === 'collections') {
        managedDatabase();
        const names = target.getCollectionInfos({type: 'collection'}).map(collection => collection.name)
            .filter(name => name !== marker && !name.startsWith('system.'));
        return {collections: names.sort().slice(0, 200), limited: names.length > 200};
    }
    if (operation === 'backup') {
        return {marker: managedDatabase().marker};
    }
    if (operation === 'prepare-delete') {
        return {marker: deletionReady().marker};
    }
    if (operation === 'finish-delete') {
        if (deletionReady().marker !== input.marker) refuse('The database changed while its backup was being prepared.');
        command(target, {dropDatabase: 1, writeConcern: {w: 'majority'}});
        registry.deleteOne({_id: input.database, marker: input.marker}, {writeConcern: {w: 'majority'}});
        return {message: 'MongoDB database deleted after backup verification.'};
    }
    const user = managedUser();
    if (operation === 'change-password') {
        command(admin, {updateUser: input.user, pwd: input.password});
        return {message: 'MongoDB password changed.'};
    }
    if (operation === 'delete-user') {
        command(admin, {dropUser: input.user});
        return {message: 'MongoDB user deleted.'};
    }
    managedDatabase();
    const roles = user.roles.filter(role => role.db !== input.database);
    if (operation === 'set-access') roles.push({role: input.profile, db: input.database});
    command(admin, {updateUser: input.user, roles});
    return {message: operation === 'set-access' ? 'MongoDB database access updated.' : 'MongoDB database access revoked.'};
}

try {
    print('ASDIG:' + JSON.stringify(execute()));
} catch (_) {
    refuse(operation === 'connect'
        ? 'Could not configure the MongoDB worker. Use an administrator with permission to create and grant roles.'
        : 'MongoDB refused the operation. Check the server status, credentials, and existing resources.');
}
